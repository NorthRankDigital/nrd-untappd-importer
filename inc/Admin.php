<?php
/**
 * The one admin screen and its actions.
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

defined( 'ABSPATH' ) || exit;

/**
 * Every action is a plain form that posts to admin-post.php, with its own nonce, for
 * administrators only.
 */
class Admin {

	const PAGE    = 'nrd_untappd_importer';
	const ACTIONS = array( 'save_settings', 'test_connection', 'get_menus', 'save_menu', 'remove_menu', 'sync_all', 'sync_menu', 'confirm_sync', 'cleanup_duplicates' );

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'styles' ) );
		add_filter( 'plugin_action_links_' . NRDUI_NAME, array( self::class, 'links' ) );
		foreach ( self::ACTIONS as $action ) {
			add_action( 'admin_post_nrd_untappd_' . $action, array( self::class, 'handle' ) );
		}
	}

	/**
	 * Adds the menu entry.
	 */
	public static function menu() {
		add_menu_page(
			__( 'Untappd Importer', 'NRDUntappedImporter' ),
			__( 'Untappd Import', 'NRDUntappedImporter' ),
			'manage_options',
			self::PAGE,
			array( self::class, 'render' ),
			NRDUI_URL . 'untappd_icon.svg',
			100
		);
	}

	/**
	 * Loads the style sheet, on this screen only.
	 *
	 * @param string $hook Current screen.
	 */
	public static function styles( $hook ) {
		if ( 'toplevel_page_' . self::PAGE === $hook ) {
			wp_enqueue_style( 'nrd-untappd-admin', NRDUI_URL . 'assets/admin.css', array(), NRDUI_VERSION );
		}
	}

	/**
	 * Adds "Settings" on the Plugins screen.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public static function links( $links ) {
		$links[] = '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Settings', 'NRDUntappedImporter' ) . '</a>';
		return $links;
	}

	/**
	 * Shows the screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		require NRDUI_PATH . 'templates/admin.php';
	}

	/**
	 * A posted value as clean text.
	 *
	 * @param string $key Field name.
	 * @return string
	 */
	private static function posted( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- handle() checks it first.
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) ) : '';
	}

	/**
	 * Runs one action, then returns to the screen with a message.
	 */
	public static function handle() {
		$action = substr( current_action(), strlen( 'admin_post_nrd_untappd_' ) );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'NRDUntappedImporter' ), 403 );
		}
		check_admin_referer( 'nrd_untappd_' . $action );

		list( $type, $message ) = self::{$action}();
		set_transient( 'nrd_untappd_notice_' . get_current_user_id(), array( $type, $message ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Saves login, schedule and email setting. An empty key field keeps the saved key.
	 *
	 * @return array Notice type and text.
	 */
	private static function save_settings() {
		$login = Api::credentials();
		$key   = self::posted( 'api_key' );
		update_option(
			'nrd_untappd_importer',
			array(
				'nrdui_untappd_email' => self::posted( 'email' ),
				'nrdui_untappd_api'   => '' !== $key ? $key : $login['key'],
			)
		);
		$interval = self::posted( 'schedule' );
		if ( isset( Schedule::intervals()[ $interval ] ) ) {
			update_option( 'nrd_untappd_importer_schedule', $interval );
			Schedule::maintain();
		}
		update_option( 'nrd_untappd_importer_notify', self::posted( 'notify' ) ? 1 : 0, false );
		return array( 'success', __( 'Settings saved.', 'NRDUntappedImporter' ) );
	}

	/**
	 * Checks the login.
	 *
	 * @return array
	 */
	private static function test_connection() {
		$answer = Api::get( 'current_user' );
		return is_wp_error( $answer )
			? array( 'error', $answer->get_error_message() )
			: array( 'success', __( 'Connected to Untappd.', 'NRDUntappedImporter' ) );
	}

	/**
	 * Fetches the list of menus.
	 *
	 * @return array
	 */
	private static function get_menus() {
		$menus = Api::menus();
		if ( is_wp_error( $menus ) ) {
			return array( 'error', $menus->get_error_message() );
		}
		update_option( 'nrd_untappd_importer_untappd_menu', $menus );
		return array( 'success', __( 'Menu list updated from Untappd.', 'NRDUntappedImporter' ) );
	}

	/**
	 * Adds a menu, or changes its names.
	 *
	 * @return array
	 */
	private static function save_menu() {
		$id     = self::posted( 'menu_id' );
		$one    = self::posted( 'singular_name' );
		$many   = self::posted( 'plural_name' );
		$menus  = Plugin::menus();
		$listed = (array) get_option( 'nrd_untappd_importer_untappd_menu', array() );

		if ( '' === $id || ( ! isset( $menus[ $id ] ) && ! isset( $listed[ $id ] ) ) ) {
			return array( 'error', __( 'Choose a menu from the list.', 'NRDUntappedImporter' ) );
		}
		if ( '' === $one || '' === $many ) {
			return array( 'error', __( 'Fill in both names.', 'NRDUntappedImporter' ) );
		}
		$changed = ! isset( $menus[ $id ] ) || $menus[ $id ]['singular_name'] !== $one;
		if ( $changed ) {
			// The category list is named after the singular name: 32 characters at most, and unique.
			if ( strlen( $one . '_category' ) > 32 ) {
				return array( 'error', __( 'The singular name is too long: use 23 characters or fewer.', 'NRDUntappedImporter' ) );
			}
			foreach ( $menus as $other_id => $other ) {
				if ( (string) $other_id !== $id && 0 === strcasecmp( $other['singular_name'], $one ) ) {
					return array( 'error', __( 'Another menu already uses that singular name.', 'NRDUntappedImporter' ) );
				}
			}
		}
		$saved        = (array) get_option( 'nrd_untappd_importer_menu', array() );
		$saved[ $id ] = array(
			'singular_name' => $one,
			'plural_name'   => $many,
			'post_type'     => $id,
		);
		update_option( 'nrd_untappd_importer_menu', $saved );
		return array( 'success', __( 'Menu saved. Press Sync now to import its items.', 'NRDUntappedImporter' ) );
	}

	/**
	 * Stops syncing a menu. Its items stay in the database.
	 *
	 * @return array
	 */
	private static function remove_menu() {
		$id    = self::posted( 'menu_id' );
		$saved = (array) get_option( 'nrd_untappd_importer_menu', array() );
		if ( ! isset( $saved[ $id ] ) ) {
			return array( 'error', __( 'That menu is not set up.', 'NRDUntappedImporter' ) );
		}
		unset( $saved[ $id ] );
		update_option( 'nrd_untappd_importer_menu', $saved );
		return array( 'success', __( 'Menu removed. Its items were not deleted.', 'NRDUntappedImporter' ) );
	}

	/**
	 * Turns sync results into a notice.
	 *
	 * @param array|null $results From Sync::run().
	 * @return array
	 */
	private static function report( $results ) {
		if ( null === $results ) {
			return array( 'warning', __( 'A sync is already running. Try again in a few minutes.', 'NRDUntappedImporter' ) );
		}
		if ( ! $results ) {
			return array( 'warning', __( 'There is no menu to sync yet.', 'NRDUntappedImporter' ) );
		}
		$bad = count(
			array_filter(
				$results,
				function ( $result ) {
					return 'ok' !== $result['result'];
				}
			)
		);
		return $bad
			? array( 'warning', __( 'Sync finished, but something needs your attention. See below.', 'NRDUntappedImporter' ) )
			: array( 'success', __( 'Sync finished.', 'NRDUntappedImporter' ) );
	}

	/**
	 * Syncs every menu.
	 *
	 * @return array
	 */
	private static function sync_all() {
		return self::report( Sync::run( 'manual' ) );
	}

	/**
	 * Syncs one menu that is set up.
	 *
	 * @return array
	 */
	private static function sync_menu() {
		$id = self::posted( 'menu_id' );
		if ( ! isset( Plugin::menus()[ $id ] ) ) {
			return array( 'error', __( 'That menu is not set up.', 'NRDUntappedImporter' ) );
		}
		return self::report( Sync::run( 'manual', array( $id ) ) );
	}

	/**
	 * Applies a held change.
	 *
	 * @return array
	 */
	private static function confirm_sync() {
		$id = self::posted( 'menu_id' );
		if ( ! isset( Plugin::menus()[ $id ] ) ) {
			return array( 'error', __( 'That menu is not set up.', 'NRDUntappedImporter' ) );
		}
		return self::report( Sync::confirm( $id, self::posted( 'hash' ) ) );
	}

	/**
	 * Moves extra copies to the Trash.
	 *
	 * @return array
	 */
	private static function cleanup_duplicates() {
		$moved = Sync::cleanup_duplicates();
		if ( null === $moved ) {
			return array( 'warning', __( 'A sync is running. Try again in a few minutes.', 'NRDUntappedImporter' ) );
		}
		/* translators: %d: number of copies. */
		return array( 'success', sprintf( _n( '%d extra copy moved to the Trash.', '%d extra copies moved to the Trash.', $moved, 'NRDUntappedImporter' ), $moved ) );
	}
}
