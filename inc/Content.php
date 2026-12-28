<?php
/**
 * The content types, categories and item fields, as 1.0.4 registered them, plus "Hide from website".
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

defined( 'ABSPATH' ) || exit;

/**
 * Everything about a menu item inside WordPress.
 */
class Content {

	const HIDDEN = '_nrd_untappd_hidden';

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( 'init', array( self::class, 'types' ) );
		add_action( 'add_meta_boxes', array( self::class, 'boxes' ) );
		add_action( 'save_post', array( self::class, 'save_fields' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'keep_hidden' ), 10, 2 );
		add_filter( 'display_post_states', array( self::class, 'state' ), 10, 2 );
	}

	/**
	 * The item fields: meta key => label. Page builders query these keys, so they don't change.
	 *
	 * @return array
	 */
	private static function fields() {
		return array(
			'style'           => __( 'Style', 'NRDUntappedImporter' ),
			'abv'             => __( 'ABV', 'NRDUntappedImporter' ),
			'containers'      => __( 'Containers', 'NRDUntappedImporter' ),
			'untappd_item_id' => __( 'Untappd Item ID', 'NRDUntappedImporter' ),
		);
	}

	/**
	 * Registers one content type and category list for each menu.
	 */
	public static function types() {
		foreach ( Plugin::menus() as $type => $menu ) {
			$type     = (string) $type;
			$one      = $menu['singular_name'];
			$many     = $menu['plural_name'];
			$taxonomy = $one . '_category';

			register_post_type(
				$type,
				array(
					'labels'      => array(
						'name'               => $many,
						'singular_name'      => $one,
						'add_new'            => 'Add New ' . $one,
						'add_new_item'       => 'Add New ' . $one,
						'edit_item'          => 'Edit ' . $one,
						'new_item'           => 'New ' . $one,
						'all_items'          => 'View ' . $many,
						'view_item'          => 'View ' . $one,
						'search_items'       => 'Search ' . $many,
						'not_found'          => 'No ' . $many . ' Found',
						'not_found_in_trash' => 'No ' . $many . ' Found in Trash',
						'menu_name'          => $many,
					),
					'menu_icon'   => 'dashicons-star-filled',
					'public'      => true,
					'has_archive' => false,
					'supports'    => array( 'title', 'editor', 'thumbnail', 'custom-fields', 'page-attributes', 'post-formats' ),
					'taxonomies'  => array( $taxonomy ),
				)
			);

			register_taxonomy(
				$taxonomy,
				array( $type ),
				array(
					'hierarchical'      => true,
					'labels'            => array(
						'name'              => $many . ' Categories',
						'singular_name'     => $one . ' Category',
						'search_items'      => 'Search ' . $many . ' Categories',
						'all_items'         => 'All ' . $many . ' Categories',
						'parent_item'       => 'Parent ' . $one . ' Category',
						'parent_item_colon' => 'Parent ' . $one . ' Category:',
						'edit_item'         => 'Edit ' . $one . ' Category',
						'update_item'       => 'Update ' . $one . ' Category',
						'add_new_item'      => 'Add New ' . $one . ' Category',
						'new_item_name'     => 'New ' . $one . ' Category Name',
						'menu_name'         => $one . ' Category',
					),
					'show_ui'           => true,
					'show_admin_column' => true,
					'query_var'         => true,
					'rewrite'           => array( 'slug' => $taxonomy ),
				)
			);
		}//end foreach
	}

	/**
	 * Whether a post type belongs to a menu.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	private static function is_menu_type( $type ) {
		return isset( Plugin::menus()[ $type ] );
	}

	/**
	 * Whether the user hid an item.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_hidden( $post_id ) {
		return (bool) get_post_meta( $post_id, self::HIDDEN, true );
	}

	/**
	 * Adds the boxes to the item edit screen.
	 *
	 * @param string $type Post type.
	 */
	public static function boxes( $type ) {
		if ( ! self::is_menu_type( $type ) ) {
			return;
		}
		add_meta_box( 'nrd-untappd-visibility', __( 'Website', 'NRDUntappedImporter' ), array( self::class, 'visibility_box' ), $type, 'side', 'high' );
		foreach ( self::fields() as $key => $label ) {
			add_meta_box( $key, $label, array( self::class, 'field_box' ), $type, 'advanced', 'default', array( 'key' => $key ) );
		}
	}

	/**
	 * The "Hide from website" box.
	 *
	 * @param \WP_Post $post The item.
	 */
	public static function visibility_box( $post ) {
		wp_nonce_field( 'nrd_untappd_item', 'nrd_untappd_item_nonce' );
		printf(
			'<p><label><input type="checkbox" name="nrd_untappd_hidden" value="1" %s> %s</label></p><p class="description">%s</p>',
			checked( self::is_hidden( $post->ID ), true, false ),
			esc_html__( 'Hide from website', 'NRDUntappedImporter' ),
			esc_html__( 'The item stays a draft, and syncing from Untappd will not show it again. Untick to show it.', 'NRDUntappedImporter' )
		);
	}

	/**
	 * One text field.
	 *
	 * @param \WP_Post $post The item.
	 * @param array    $box  Box settings.
	 */
	public static function field_box( $post, $box ) {
		$key = $box['args']['key'];
		printf(
			'<input type="text" class="widefat" id="nrd-field-%1$s" name="%1$s" value="%2$s" aria-label="%3$s">',
			esc_attr( $key ),
			esc_attr( get_post_meta( $post->ID, $key, true ) ),
			esc_attr( $box['title'] )
		);
	}

	/**
	 * Whether this request is the edit form of the given item.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_edit_form( $post_id ) {
		return isset( $_POST['nrd_untappd_item_nonce'], $_POST['post_ID'] )
			&& (int) $_POST['post_ID'] === (int) $post_id
			&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nrd_untappd_item_nonce'] ) ), 'nrd_untappd_item' )
			&& current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Saves the text fields.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function save_fields( $post_id ) {
		if ( ! self::is_edit_form( $post_id ) ) {
			return;
		}
		foreach ( array_keys( self::fields() ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in is_edit_form().
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- left slashed, as update_post_meta() expects.
				update_post_meta( $post_id, $key, sanitize_text_field( $_POST[ $key ] ) );
			}
		}
	}

	/**
	 * Keeps a hidden item a draft however it is saved, and shows it again when unticked.
	 *
	 * @param array $data    Post data about to be saved.
	 * @param array $postarr What was asked for.
	 * @return array
	 */
	public static function keep_hidden( $data, $postarr ) {
		$id = empty( $postarr['ID'] ) ? 0 : (int) $postarr['ID'];
		if ( ! $id || ! self::is_menu_type( $data['post_type'] ) || in_array( $data['post_status'], array( 'trash', 'auto-draft' ), true ) ) {
			return $data;
		}
		$was    = self::is_hidden( $id );
		$hidden = $was;
		if ( self::is_edit_form( $id ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in is_edit_form().
			$hidden = ! empty( $_POST['nrd_untappd_hidden'] );
			if ( $hidden ) {
				update_post_meta( $id, self::HIDDEN, 1 );
			} else {
				delete_post_meta( $id, self::HIDDEN );
			}
		}
		if ( $hidden ) {
			$data['post_status'] = 'draft';
		} elseif ( $was ) {
			$data['post_status'] = 'publish';
		}
		return $data;
	}

	/**
	 * Marks hidden items in the item list.
	 *
	 * @param array    $states Labels after the title.
	 * @param \WP_Post $post   The item.
	 * @return array
	 */
	public static function state( $states, $post ) {
		if ( self::is_menu_type( $post->post_type ) && self::is_hidden( $post->ID ) ) {
			$states['nrd_untappd_hidden'] = __( 'Hidden from website', 'NRDUntappedImporter' );
		}
		return $states;
	}
}
