<?php
/**
 * The Untappd Importer screen.
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

defined( 'ABSPATH' ) || exit;

( function () {
	$menus      = Plugin::menus();
	$status     = Sync::status();
	$duplicates = Sync::duplicates();
	$login      = Api::credentials();
	$connection = (array) get_option( 'nrd_untappd_importer_connection', array() );
	$history    = (array) get_option( 'nrd_untappd_importer_history', array() );
	$listed     = (array) get_option( 'nrd_untappd_importer_untappd_menu', array() );
	$interval   = (string) get_option( 'nrd_untappd_importer_schedule', '' );
	$next       = wp_next_scheduled( Schedule::HOOK );
	$format     = get_option( 'date_format' ) . ', ' . get_option( 'time_format' );
	$notice_key = 'nrd_untappd_notice_' . get_current_user_id();
	$notice     = get_transient( $notice_key );
	delete_transient( $notice_key );

	$when  = function ( $time ) use ( $format ) {
		return wp_date( $format, $time );
	};
	$words = array(
		'ok'      => __( 'OK', 'NRDUntappedImporter' ),
		'warning' => __( 'Warning', 'NRDUntappedImporter' ),
		'held'    => __( 'On hold', 'NRDUntappedImporter' ),
		'failed'  => __( 'Failed', 'NRDUntappedImporter' ),
	);
	// Opens a form for one action; the caller adds fields and closes it.
	$form   = function ( $action, $attributes = '' ) {
		printf( '<form method="post" action="%s" %s>', esc_url( admin_url( 'admin-post.php' ) ), $attributes ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed strings below.
		printf( '<input type="hidden" name="action" value="nrd_untappd_%s">', esc_attr( $action ) );
		wp_nonce_field( 'nrd_untappd_' . $action, '_wpnonce', false );
	};
	$button = function ( $action, $label, $css = 'button', array $fields = array(), $confirm = '', $name = '' ) use ( $form ) {
		$form( $action, 'class="nrd-inline"' );
		foreach ( $fields as $key => $value ) {
			printf( '<input type="hidden" name="%s" value="%s">', esc_attr( $key ), esc_attr( $value ) );
		}
		printf(
			'<button type="submit" class="%s"%s%s>%s</button></form>',
			esc_attr( $css ),
			$confirm ? ' onclick="return confirm(' . esc_attr( wp_json_encode( $confirm ) ) . ')"' : '',
			$name ? ' aria-label="' . esc_attr( $name ) . '"' : '',
			esc_html( $label )
		);
	};

	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only chooses which form to show.
	$edit = isset( $_GET['edit'] ) ? sanitize_text_field( wp_unslash( $_GET['edit'] ) ) : '';
	$edit = isset( $menus[ $edit ] ) ? $edit : '';

	echo '<div class="wrap nrd-untappd"><h1>' . esc_html__( 'Untappd Importer', 'NRDUntappedImporter' ) . '</h1>';

	if ( is_array( $notice ) ) {
		printf( '<div class="notice notice-%s" role="status"><p>%s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}

	// What needs a decision or a look comes first.
	foreach ( $menus as $id => $menu ) {
		$id   = (string) $id;
		$last = isset( $status['menus'][ $id ] ) ? $status['menus'][ $id ] : array();
		if ( ! $last || 'ok' === $last['result'] ) {
			continue;
		}
		printf(
			'<div class="notice notice-%s inline"><p><strong>%s:</strong> %s</p>',
			'failed' === $last['result'] ? 'error' : 'warning',
			esc_html( $menu['plural_name'] ),
			esc_html( $last['message'] )
		);
		if ( 'held' === $last['result'] ) {
			echo '<p>' . esc_html__( 'If the menu in Untappd really changed this much, apply the change. If not, fix it in Untappd and sync again.', 'NRDUntappedImporter' ) . '</p><div class="nrd-actions">';
			$button(
				'confirm_sync',
				__( 'Apply this change', 'NRDUntappedImporter' ),
				'button',
				array(
					'menu_id' => $id,
					'hash'    => $last['held']['hash'],
				),
				__( 'Take these items off the website?', 'NRDUntappedImporter' )
			);
			echo '</div>';
		}
		echo '</div>';
	}//end foreach

	if ( $duplicates ) {
		$extras = 0;
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Some items exist more than once.', 'NRDUntappedImporter' ) . '</strong> '
			. esc_html__( 'Version 1.0.4 could create a second copy when a beer came back. Check the list, then move the extra copies to the Trash.', 'NRDUntappedImporter' ) . '</p>';
		echo '<details><summary>' . esc_html__( 'Show the list', 'NRDUntappedImporter' ) . '</summary><ul class="ul-disc">';
		foreach ( $duplicates as $id => $groups ) {
			foreach ( $groups as $group ) {
				$extras += count( $group['extras'] );
				$links   = array();
				foreach ( $group['extras'] as $post_id ) {
					$links[] = sprintf( '<a href="%s">#%d</a>', esc_url( (string) get_edit_post_link( $post_id ) ), (int) $post_id );
				}
				printf(
					'<li>%s (%s): %s <a href="%s">#%d</a>, %s %s</li>',
					esc_html( get_the_title( $group['keep'] ) ),
					esc_html( isset( $menus[ $id ] ) ? $menus[ $id ]['plural_name'] : $id ),
					esc_html__( 'keep', 'NRDUntappedImporter' ),
					esc_url( (string) get_edit_post_link( $group['keep'] ) ),
					(int) $group['keep'],
					esc_html__( 'move to Trash', 'NRDUntappedImporter' ),
					wp_kses( implode( ', ', $links ), array( 'a' => array( 'href' => array() ) ) )
				);
			}
		}
		echo '</ul></details><div class="nrd-actions">';
		$button(
			'cleanup_duplicates',
			/* translators: %d: number of copies. */
			sprintf( __( 'Move extra copies to the Trash (%d)', 'NRDUntappedImporter' ), $extras ),
			'button',
			array(),
			__( 'Move the extra copies to the Trash? WordPress empties the Trash after a while.', 'NRDUntappedImporter' )
		);
		echo '</div></div>';
	}//end if

	// Status.
	$last_time = 0;
	$worst     = '';
	$rank      = array(
		'ok'      => 1,
		'warning' => 2,
		'held'    => 3,
		'failed'  => 4,
	);
	foreach ( array_intersect_key( $status['menus'], $menus ) as $last ) {
		$last_time = max( $last_time, $last['time'] );
		if ( '' === $worst || $rank[ $last['result'] ] > $rank[ $worst ] ) {
			$worst = $last['result'];
		}
	}
	echo '<div class="card"><h2>' . esc_html__( 'Status', 'NRDUntappedImporter' ) . '</h2><dl>';
	echo '<dt>' . esc_html__( 'Last sync', 'NRDUntappedImporter' ) . '</dt><dd>';
	echo $last_time ? esc_html( $when( $last_time ) . ' · ' . $words[ $worst ] ) : esc_html__( 'Not yet', 'NRDUntappedImporter' );
	echo '</dd><dt>' . esc_html__( 'Next sync', 'NRDUntappedImporter' ) . '</dt><dd>';
	if ( ! $next ) {
		esc_html_e( 'Not scheduled', 'NRDUntappedImporter' );
	} elseif ( $next <= time() ) {
		esc_html_e( 'Due now; runs with the next visit to the site', 'NRDUntappedImporter' );
	} else {
		/* translators: %s: a length of time such as "2 hours". */
		echo esc_html( $when( $next ) . ' (' . sprintf( __( 'in %s', 'NRDUntappedImporter' ), human_time_diff( time(), $next ) ) . ')' );
	}
	echo '</dd><dt>' . esc_html__( 'Connection', 'NRDUntappedImporter' ) . '</dt><dd>';
	if ( ! $connection ) {
		esc_html_e( 'Not checked yet', 'NRDUntappedImporter' );
	} else {
		echo esc_html( ( $connection['ok'] ? __( 'Working', 'NRDUntappedImporter' ) : __( 'Not working', 'NRDUntappedImporter' ) ) . ' · ' . $when( $connection['time'] ) );
		if ( ! $connection['ok'] ) {
			echo '<br>' . esc_html( $connection['message'] );
		}
	}
	echo '</dd></dl><div class="nrd-actions">';
	$button( 'sync_all', __( 'Sync now', 'NRDUntappedImporter' ), 'button button-primary' );
	$button( 'test_connection', __( 'Check connection', 'NRDUntappedImporter' ) );
	echo '</div></div>';

	// Menus.
	echo '<h2>' . esc_html__( 'Menus', 'NRDUntappedImporter' ) . '</h2>';
	if ( ! $menus ) {
		echo '<p>' . esc_html__( 'No menus yet. Save your login below, get the menu list, then add a menu.', 'NRDUntappedImporter' ) . '</p>';
	} else {
		echo '<table class="widefat striped nrd-stack"><thead><tr>';
		foreach ( array( __( 'Menu', 'NRDUntappedImporter' ), __( 'Items', 'NRDUntappedImporter' ), __( 'Last sync', 'NRDUntappedImporter' ), __( 'Actions', 'NRDUntappedImporter' ) ) as $heading ) {
			echo '<th scope="col">' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $menus as $id => $menu ) {
			$id    = (string) $id;
			$count = wp_count_posts( $id );
			$shown = isset( $count->publish ) ? (int) $count->publish : 0;
			$off   = 0;
			foreach ( array( 'draft', 'pending', 'private', 'future' ) as $state ) {
				$off += isset( $count->$state ) ? (int) $count->$state : 0;
			}
			$last = isset( $status['menus'][ $id ] ) ? $status['menus'][ $id ] : array();
			printf(
				'<tr><td data-label="%s"><a href="%s"><strong>%s</strong></a><br><span class="description">%s</span></td>',
				esc_attr__( 'Menu', 'NRDUntappedImporter' ),
				esc_url( admin_url( 'edit.php?post_type=' . rawurlencode( $id ) ) ),
				esc_html( $menu['plural_name'] ),
				/* translators: %s: Untappd menu ID. */
				esc_html( sprintf( __( 'Untappd menu %s', 'NRDUntappedImporter' ), $id ) )
			);
			/* translators: 1: items shown, 2: items not shown. */
			printf( '<td data-label="%s">%s</td>', esc_attr__( 'Items', 'NRDUntappedImporter' ), esc_html( sprintf( __( '%1$d shown, %2$d not shown', 'NRDUntappedImporter' ), $shown, $off ) ) );
			printf(
				'<td data-label="%s">%s</td><td data-label="%s"><div class="nrd-actions">',
				esc_attr__( 'Last sync', 'NRDUntappedImporter' ),
				$last ? esc_html( $words[ $last['result'] ] . ' · ' . $when( $last['time'] ) ) : esc_html__( 'Not yet', 'NRDUntappedImporter' ),
				esc_attr__( 'Actions', 'NRDUntappedImporter' )
			);
			/* translators: %s: menu name. */
			$button( 'sync_menu', __( 'Sync', 'NRDUntappedImporter' ), 'button', array( 'menu_id' => $id ), '', sprintf( __( 'Sync %s now', 'NRDUntappedImporter' ), $menu['plural_name'] ) );
			printf(
				'<a class="button" href="%s">%s</a>',
				esc_url( add_query_arg( 'edit', $id, admin_url( 'admin.php?page=' . Admin::PAGE ) ) . '#nrd-menu-form' ),
				esc_html__( 'Rename', 'NRDUntappedImporter' )
			);
			$button( 'remove_menu', __( 'Remove', 'NRDUntappedImporter' ), 'button button-link-delete', array( 'menu_id' => $id ), __( 'Stop syncing this menu? Its items are not deleted.', 'NRDUntappedImporter' ) );
			echo '</div></td></tr>';
		}//end foreach
		echo '</tbody></table>';
	}//end if

	// Add or rename a menu.
	$choices = array_diff_key( $listed, $menus );
	echo '<div class="card" id="nrd-menu-form"><h2>' . esc_html( $edit ? __( 'Rename menu', 'NRDUntappedImporter' ) : __( 'Add a menu', 'NRDUntappedImporter' ) ) . '</h2>';
	if ( $edit || $choices ) {
		$form( 'save_menu' );
		if ( $edit ) {
			printf( '<input type="hidden" name="menu_id" value="%s">', esc_attr( $edit ) );
			echo '<p class="description">' . esc_html__( 'Changing the singular name starts a new, empty category list, and page builder settings that use the old one need updating.', 'NRDUntappedImporter' ) . '</p>';
		} else {
			echo '<p><label for="nrd-menu-id">' . esc_html__( 'Untappd menu', 'NRDUntappedImporter' ) . '</label><br><select id="nrd-menu-id" name="menu_id">';
			foreach ( $choices as $id => $name ) {
				printf( '<option value="%s">%s</option>', esc_attr( $id ), esc_html( $name ) );
			}
			echo '</select></p>';
		}
		foreach ( array(
			'singular_name' => array( __( 'Name for one item', 'NRDUntappedImporter' ), __( 'e.g. Cocktail', 'NRDUntappedImporter' ) ),
			'plural_name'   => array( __( 'Name for several', 'NRDUntappedImporter' ), __( 'e.g. Cocktails', 'NRDUntappedImporter' ) ),
		) as $field => $text ) {
			printf(
				'<p><label for="nrd-%1$s">%2$s</label><br><input type="text" class="regular-text" id="nrd-%1$s" name="%1$s" value="%3$s" placeholder="%4$s" required%5$s></p>',
				esc_attr( $field ),
				esc_html( $text[0] ),
				esc_attr( $edit ? $menus[ $edit ][ $field ] : '' ),
				esc_attr( $text[1] ),
				'singular_name' === $field ? ' maxlength="23"' : ''
			);
		}
		echo '<p><button type="submit" class="button">' . esc_html( $edit ? __( 'Save names', 'NRDUntappedImporter' ) : __( 'Add menu', 'NRDUntappedImporter' ) ) . '</button></p></form>';
	} else {
		echo '<p>' . esc_html(
			$listed
				? __( 'Every menu in the list is set up. If you made a new one in Untappd, get the list again.', 'NRDUntappedImporter' )
				: __( 'Get the list from Untappd to choose a menu.', 'NRDUntappedImporter' )
		) . '</p>';
	}//end if
	echo '<div class="nrd-actions">';
	$button( 'get_menus', __( 'Get menu list from Untappd', 'NRDUntappedImporter' ) );
	echo '</div></div>';

	// History.
	echo '<h2>' . esc_html__( 'History', 'NRDUntappedImporter' ) . '</h2>';
	if ( ! $history ) {
		echo '<p>' . esc_html__( 'Nothing yet.', 'NRDUntappedImporter' ) . '</p>';
	} else {
		echo '<ul class="nrd-history">';
		foreach ( array_slice( $history, 0, 15 ) as $line ) {
			$head = array_filter(
				array(
					$when( $line['time'] ),
					$line['menu'],
					'scheduled' === $line['trigger'] ? __( 'scheduled', 'NRDUntappedImporter' ) : __( 'by hand', 'NRDUntappedImporter' ),
					$words[ $line['result'] ],
				)
			);
			printf( '<li class="nrd-%s"><strong>%s</strong><br>%s</li>', esc_attr( $line['result'] ), esc_html( implode( ' · ', $head ) ), esc_html( $line['message'] ) );
		}
		echo '</ul>';
	}

	// Settings.
	echo '<h2>' . esc_html__( 'Settings', 'NRDUntappedImporter' ) . '</h2>';
	$form( 'save_settings' );
	echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="nrd-email">' . esc_html__( 'Untappd email', 'NRDUntappedImporter' ) . '</label></th>';
	printf( '<td><input type="email" class="regular-text" id="nrd-email" name="email" value="%s" autocomplete="off"></td></tr>', esc_attr( $login['email'] ) );
	echo '<tr><th scope="row"><label for="nrd-key">' . esc_html__( 'Read-only API key', 'NRDUntappedImporter' ) . '</label></th><td>';
	echo '<input type="password" class="regular-text" id="nrd-key" name="api_key" value="" autocomplete="new-password" aria-describedby="nrd-key-help">';
	echo '<p class="description" id="nrd-key-help">' . esc_html(
		'' !== $login['key']
			? __( 'A key is saved. Leave this empty to keep it.', 'NRDUntappedImporter' )
			: __( 'No key saved yet. You need an Untappd for Business account.', 'NRDUntappedImporter' )
	) . '</p></td></tr>';
	echo '<tr><th scope="row"><label for="nrd-schedule">' . esc_html__( 'Sync automatically', 'NRDUntappedImporter' ) . '</label></th><td><select id="nrd-schedule" name="schedule">';
	foreach ( Schedule::intervals() as $value => $label ) {
		printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $interval ? $interval : 'never', $value, false ), esc_html( $label ) );
	}
	echo '</select></td></tr><tr><th scope="row">' . esc_html__( 'Problems', 'NRDUntappedImporter' ) . '</th><td><label>';
	printf( '<input type="checkbox" name="notify" value="1"%s> ', checked( (bool) get_option( 'nrd_untappd_importer_notify' ), true, false ) );
	/* translators: %s: email address. */
	echo esc_html( sprintf( __( 'Email %s when scheduled syncs keep failing', 'NRDUntappedImporter' ), get_option( 'admin_email' ) ) );
	echo '</label></td></tr></table><p><button type="submit" class="button button-primary">' . esc_html__( 'Save settings', 'NRDUntappedImporter' ) . '</button></p></form>';

	echo '<p class="description">' . esc_html__( 'This plugin creates content types for your menus; your theme or page builder shows them. North Rank Digital is not associated with Untappd.', 'NRDUntappedImporter' )
		. ' ' . esc_html__( 'Questions:', 'NRDUntappedImporter' ) . ' <a href="mailto:support@northrankdigital.com">support@northrankdigital.com</a></p></div>';
} )();
