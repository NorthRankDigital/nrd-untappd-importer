<?php
/**
 * Start up, activation and deactivation.
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the parts together.
 */
class Plugin {

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		Content::register();
		Schedule::register();
		Admin::register();
	}

	/**
	 * Creates the options 1.0.4 created, if they are missing.
	 */
	public static function activate() {
		add_option( 'nrd_untappd_importer', array() );
		add_option( 'nrd_untappd_importer_menu', array() );
		add_option( 'nrd_untappd_importer_api_creds', 0 );
		add_option( 'nrd_untappd_importer_schedule', '' );
		flush_rewrite_rules();
	}

	/**
	 * Stops the schedule. Content and settings stay.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( Schedule::HOOK );
		flush_rewrite_rules();
	}

	/**
	 * The menus that are set up, keyed by Untappd menu ID (which is also the post type).
	 *
	 * @return array
	 */
	public static function menus() {
		$menus = array();
		foreach ( (array) get_option( 'nrd_untappd_importer_menu', array() ) as $menu ) {
			if ( is_array( $menu ) && ! empty( $menu['post_type'] ) ) {
				$menus[ (string) $menu['post_type'] ] = array(
					'post_type'     => (string) $menu['post_type'],
					'singular_name' => isset( $menu['singular_name'] ) ? (string) $menu['singular_name'] : '',
					'plural_name'   => isset( $menu['plural_name'] ) ? (string) $menu['plural_name'] : '',
				);
			}
		}
		return $menus;
	}
}
