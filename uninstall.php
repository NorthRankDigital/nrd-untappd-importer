<?php
/**
 * Runs when the plugin is deleted. Removes what the plugin imported and its settings.
 * Items added by hand (no Untappd ID) stay in the database.
 *
 * @package NRDUntappdImporter
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

( function () {
	$menus = (array) get_option( 'nrd_untappd_importer_menu', array() );

	foreach ( $menus as $menu ) {
		if ( empty( $menu['post_type'] ) ) {
			continue;
		}
		$type     = (string) $menu['post_type'];
		$taxonomy = ( isset( $menu['singular_name'] ) ? $menu['singular_name'] : '' ) . '_category';
		$ids      = get_posts(
			array(
				'post_type'   => $type,
				'post_status' => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft' ),
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			if ( '' !== (string) get_post_meta( $id, 'untappd_item_id', true ) ) {
				wp_delete_post( $id, true );
			} else {
				delete_post_meta( $id, '_nrd_untappd_hidden' );
			}
		}

		// The plugin is not loaded here, so the categories must be registered to be removed.
		register_taxonomy( $taxonomy, array( $type ), array( 'hierarchical' => true ) );
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$used = get_objects_in_term( $term->term_id, $taxonomy );
			if ( is_array( $used ) && ! $used ) {
				wp_delete_term( $term->term_id, $taxonomy );
			}
		}
	}//end foreach

	foreach ( array( '', '_menu', '_api_creds', '_untappd_menu', '_schedule', '_status', '_history', '_lock', '_notify', '_connection', '_version' ) as $suffix ) {
		delete_option( 'nrd_untappd_importer' . $suffix );
	}
	wp_clear_scheduled_hook( 'nrd_untappd_importer_sync' );
} )();
