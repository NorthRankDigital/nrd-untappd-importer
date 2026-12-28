<?php
/**
 * Behaviour tests, run with `wp eval-file` inside WordPress (see run.sh). The same file runs against
 * 1.0.4, where the tests for the bugs are expected to fail.
 */

defined( 'ABSPATH' ) || exit;

require __DIR__ . '/fake-api.php';

$GLOBALS['nrd_results'] = array(
	'pass' => 0,
	'fail' => 0,
);
$GLOBALS['nrd_errors']  = array();
$GLOBALS['nrd_mail']    = array();

// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- collects warnings for the tests.
set_error_handler(
	function ( $no, $message, $file, $line ) {
		if ( false !== strpos( $file, 'nrd-untappd-importer' ) && false === strpos( $file, 'plugin-update-checker' ) ) {
			$GLOBALS['nrd_errors'][] = "$message in " . basename( $file ) . ":$line";
		}
		return false;
	}
);
add_filter(
	'pre_wp_mail',
	function ( $pre, $atts ) {
		$GLOBALS['nrd_mail'][] = $atts;
		return true;
	},
	10,
	2
);

function nrd_reset() {
	global $wpdb;
	foreach ( array( '111', '222' ) as $type ) {
		foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s", $type ) ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
	}
	foreach ( array( 'status', 'history', 'lock', 'notify' ) as $name ) {
		delete_option( "nrd_untappd_importer_$name" );
	}
	$GLOBALS['nrd_fake']['menus']    = array();
	$GLOBALS['nrd_fake']['requests'] = array();
	$GLOBALS['nrd_fake']['during']   = null;
	$GLOBALS['nrd_errors']           = array();
	$GLOBALS['nrd_mail']             = array();
	$_POST                           = array();
	$_REQUEST                        = array();
}

/** The scheduled sync, under whichever hook this version uses. */
function nrd_sync() {
	try {
		do_action( has_action( 'nrd_untappd_importer_sync' ) ? 'nrd_untappd_importer_sync' : 'update_data_event' );
	} catch ( Throwable $e ) {
		$GLOBALS['nrd_errors'][] = get_class( $e ) . ': ' . $e->getMessage();
	}
}

function nrd_menu( $menu_id, array $items ) {
	$GLOBALS['nrd_fake']['menus'][ $menu_id ] = nrd_fake_menu( $menu_id, $items );
}

/** Posts of a menu that stand for an Untappd item, in any status but trash. */
function nrd_posts( $menu_id, $item_id = null, $status = array( 'publish', 'draft', 'pending', 'private', 'future' ) ) {
	$args = array(
		'post_type'   => (string) $menu_id,
		'post_status' => $status,
		'numberposts' => -1,
		'orderby'     => 'ID',
		'order'       => 'ASC',
		'fields'      => 'ids',
	);
	if ( null !== $item_id ) {
		$args['meta_key']   = 'untappd_item_id';
		$args['meta_value'] = (string) $item_id;
	}
	return get_posts( $args );
}

function nrd_shown( $menu_id ) {
	return count( nrd_posts( $menu_id, null, array( 'publish' ) ) );
}

function nrd_add( $menu_id, $title, $item_id = '', $status = 'publish' ) {
	$id = wp_insert_post(
		array(
			'post_type'   => (string) $menu_id,
			'post_title'  => $title,
			'post_status' => $status,
		)
	);
	update_post_meta( $id, 'untappd_item_id', $item_id );
	return $id;
}

function nrd_check( $ok, $what ) {
	if ( ! $ok ) {
		throw new RuntimeException( $what );
	}
}

function nrd_test( $name, callable $test ) {
	nrd_reset();
	try {
		$test();
		++$GLOBALS['nrd_results']['pass'];
		echo "ok    $name\n";
	} catch ( Throwable $e ) {
		++$GLOBALS['nrd_results']['fail'];
		echo "FAIL  $name: " . $e->getMessage() . "\n";
	}
}

/** Calls an admin action as the current user. Returns once WordPress would have ended the request. */
function nrd_request( $hook, array $post ) {
	$_POST    = $post;
	$_REQUEST = $post;
	$die      = function () {
		return function () {
			throw new RuntimeException( 'nrd-died' );
		};
	};
	$redirect = function () {
		throw new RuntimeException( 'nrd-redirected' );
	};
	add_filter( 'wp_doing_ajax', '__return_true' );
	add_filter( 'wp_die_ajax_handler', $die );
	add_filter( 'wp_die_handler', $die );
	add_filter( 'wp_redirect', $redirect, -1000 );
	ob_start();
	try {
		do_action( $hook );
	} catch ( RuntimeException $e ) {
		if ( 0 !== strpos( $e->getMessage(), 'nrd-' ) ) {
			throw $e;
		}
	} finally {
		ob_end_clean();
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $die );
		remove_filter( 'wp_die_handler', $die );
		remove_filter( 'wp_redirect', $redirect, -1000 );
	}
}

nrd_test(
	'1 a beer that leaves and returns is the same post, published again',
	function () {
		nrd_menu( 111, array( 1, 2, 3 ) );
		nrd_sync();
		$first = nrd_posts( 111, 2 );
		nrd_menu( 111, array( 1, 3 ) );
		nrd_sync();
		nrd_check( 'draft' === get_post_status( $first[0] ), 'the beer that left is not a draft' );
		nrd_menu( 111, array( 1, 2, 3 ) );
		nrd_sync();
		$now = nrd_posts( 111, 2 );
		nrd_check( 1 === count( $now ), count( $now ) . ' copies of the returned beer' );
		nrd_check( 'publish' === get_post_status( $first[0] ), 'the original was not published again' );
	}
);

nrd_test(
	'1 existing duplicates are only reported, and cleaned up when asked (never deleted)',
	function () {
		$old = nrd_add( 111, 'Old copy', '5', 'draft' );
		$new = nrd_add( 111, 'New copy', '5' );
		nrd_menu( 111, array( 5 ) );
		nrd_sync();
		nrd_check( class_exists( 'NRD_Untappd\\Sync' ), 'no duplicate report in this version' );
		nrd_check( 2 === count( nrd_posts( 111, 5 ) ), 'a sync removed a copy by itself' );
		$found = NRD_Untappd\Sync::duplicates();
		nrd_check( isset( $found['111'][0] ) && 1 === count( $found['111'][0]['extras'] ), 'duplicate not reported' );
		$keep  = $found['111'][0]['keep'];
		$extra = $found['111'][0]['extras'][0];
		NRD_Untappd\Sync::cleanup_duplicates();
		nrd_check( 'trash' === get_post_status( $extra ), 'extra copy is not in the Trash' );
		nrd_check( 'publish' === get_post_status( $keep ), 'kept copy is not shown' );
		nrd_check( array( $old, $new ) === array( min( $keep, $extra ), max( $keep, $extra ) ), 'wrong posts' );
	}
);

nrd_test(
	'2 hand-added items are left alone',
	function () {
		$hand = nrd_add( 111, 'House cider' );
		nrd_menu( 111, array( 1 ) );
		nrd_sync();
		nrd_menu( 111, array( 2 ) );
		nrd_sync();
		nrd_check( 'publish' === get_post_status( $hand ), 'the hand-added item was turned into ' . get_post_status( $hand ) );
	}
);

$broken = array(
	'3 a menu with an empty section list keeps the items' => array(
		'menu' => array(
			'id'       => 111,
			'sections' => array(),
		),
	),
	'3 a menu with no items keeps the items'              => nrd_fake_menu( 111, array() ),
	'3 an answer without a menu keeps the items'          => array( 'something' => 'else' ),
	'3 a menu without sections keeps the items'           => array( 'menu' => array( 'id' => 111 ) ),
	'3 a server error with a JSON body keeps the items'   => array(
		'__code' => 500,
		'__body' => '{"message":"down"}',
	),
	'3 a cut-off answer keeps the items'                  => array( '__body' => '{"menu":{"id":111,"sec' ),
	'3 an empty body keeps the items'                     => array( '__body' => '' ),
	'3 a plain-text error field keeps the items'          => array( 'error' => 'Nope' ),
	'3 a network failure keeps the items'                 => array( '__wp_error' => 'timed out' ),
);
foreach ( $broken as $name => $answer ) {
	nrd_test(
		$name,
		function () use ( $answer ) {
			nrd_menu( 111, array( 1, 2, 3, 4 ) );
			nrd_sync();
			$GLOBALS['nrd_fake']['menus'][111] = $answer;
			nrd_sync();
			nrd_check( 4 === nrd_shown( 111 ), nrd_shown( 111 ) . ' of 4 still shown' );
			nrd_check( ! $GLOBALS['nrd_errors'], 'PHP errors: ' . implode( '; ', array_slice( $GLOBALS['nrd_errors'], 0, 2 ) ) );
			$status = get_option( 'nrd_untappd_importer_status' );
			nrd_check( isset( $status['menus']['111']['result'] ) && 'ok' !== $status['menus']['111']['result'], 'no warning recorded' );
		}
	);
}

nrd_test(
	'3 a partial answer updates what it can and removes nothing',
	function () {
		nrd_menu( 111, array( 1, 2, 3, 4 ) );
		nrd_sync();
		nrd_menu( 111, array( nrd_fake_item( 1, 'Renamed' ), array( 'name' => 'No id' ) ) );
		nrd_sync();
		nrd_check( 4 === nrd_shown( 111 ), nrd_shown( 111 ) . ' of 4 still shown' );
		nrd_check( 'Renamed' === get_the_title( nrd_posts( 111, 1 )[0] ), 'good item not updated' );
	}
);

nrd_test(
	'3 removing most of a menu waits for a yes',
	function () {
		nrd_menu( 111, array( 1, 2, 3, 4, 5, 6 ) );
		nrd_sync();
		nrd_menu( 111, array( 1, 7 ) );
		nrd_sync();
		nrd_check( 6 === nrd_shown( 111 ), nrd_shown( 111 ) . ' of 6 still shown' );
		nrd_check( ! nrd_posts( 111, 7 ), 'a held sync added items' );
		$status = get_option( 'nrd_untappd_importer_status' );
		$hash   = $status['menus']['111']['held']['hash'];
		nrd_menu( 111, array( 1, 8 ) );
		NRD_Untappd\Sync::confirm( '111', $hash );
		nrd_check( 6 === nrd_shown( 111 ), 'a yes for one change applied a different one' );
		$status = get_option( 'nrd_untappd_importer_status' );
		NRD_Untappd\Sync::confirm( '111', $status['menus']['111']['held']['hash'] );
		nrd_check( 2 === nrd_shown( 111 ), nrd_shown( 111 ) . ' shown after confirming, expected 2' );
	}
);

nrd_test(
	'3 an ordinary change goes through without asking',
	function () {
		nrd_menu( 111, array( 1, 2, 3, 4, 5, 6 ) );
		nrd_sync();
		nrd_menu( 111, array( 1, 2, 3, 7 ) );
		nrd_sync();
		nrd_check( 4 === nrd_shown( 111 ), nrd_shown( 111 ) . ' shown, expected 4' );
	}
);

nrd_test(
	'4 a subscriber cannot run any plugin action',
	function () {
		$user = username_exists( 'sub' );
		$user = $user ? $user : wp_create_user( 'sub', wp_generate_password(), 'sub@example.test' );
		wp_set_current_user( $user );
		nrd_menu( 111, array( 1 ) );
		$hooks = array( 'wp_ajax_test_api', 'wp_ajax_get_menus', 'wp_ajax_sync_menu' );
		foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
			if ( 0 === strpos( $hook, 'admin_post_nrd_untappd_' ) || 0 === strpos( $hook, 'wp_ajax_nrd_untappd_' ) ) {
				$hooks[] = $hook;
			}
		}
		foreach ( $hooks as $hook ) {
			nrd_request(
				$hook,
				array(
					'item_id' => '111',
					'menu_id' => '111',
				)
			);
		}
		wp_set_current_user( 0 );
		nrd_check( ! $GLOBALS['nrd_fake']['requests'], count( $GLOBALS['nrd_fake']['requests'] ) . ' API requests made for a subscriber' );
		nrd_check( 0 === nrd_shown( 111 ), 'a subscriber changed the menu' );
	}
);

nrd_test(
	'4 an administrator needs a nonce, and only a set-up menu is accepted',
	function () {
		wp_set_current_user( 1 );
		nrd_menu( 111, array( 1 ) );
		nrd_menu( 999, array( 1 ) );
		nrd_request( 'wp_ajax_sync_menu', array( 'item_id' => '111' ) );
		nrd_request( 'admin_post_nrd_untappd_sync_menu', array( 'menu_id' => '111' ) );
		nrd_check( ! $GLOBALS['nrd_fake']['requests'], 'ran without a nonce' );
		$nonce = wp_create_nonce( 'nrd_untappd_sync_menu' );
		nrd_request(
			'admin_post_nrd_untappd_sync_menu',
			array(
				'menu_id'  => '999',
				'_wpnonce' => $nonce,
			)
		);
		nrd_check( ! $GLOBALS['nrd_fake']['requests'], 'asked Untappd for a menu that is not set up' );
		nrd_request(
			'admin_post_nrd_untappd_sync_menu',
			array(
				'menu_id'  => '111',
				'_wpnonce' => $nonce,
			)
		);
		wp_set_current_user( 0 );
		nrd_check( 1 === nrd_shown( 111 ), 'the real request did not sync' );
	}
);

nrd_test(
	'5 one failing menu does not stop the others',
	function () {
		$GLOBALS['nrd_fake']['menus'][111] = array( 'error' => array( 'detail' => 'Menu gone' ) );
		nrd_menu( 222, array( 1 ) );
		nrd_sync();
		nrd_check( 1 === nrd_shown( 222 ), 'the second menu was not synced' );
	}
);

nrd_test(
	'6 no generic names are left',
	function () {
		nrd_check( ! class_exists( 'Inc\\Init', false ), 'classes in the Inc namespace' );
		foreach ( array( 'update_data_event', 'wp_ajax_test_api', 'wp_ajax_get_menus', 'wp_ajax_sync_menu' ) as $hook ) {
			nrd_check( ! has_action( $hook ), "hook $hook is used" );
		}
	}
);

nrd_test(
	'6 the old schedule moves to the new name on update',
	function () {
		wp_clear_scheduled_hook( 'nrd_untappd_importer_sync' );
		$when = time() + 1234;
		wp_schedule_event( $when, 'daily', 'update_data_event' );
		delete_option( 'nrd_untappd_importer_version' );
		nrd_check( class_exists( 'NRD_Untappd\\Schedule' ), 'no schedule move in this version' );
		NRD_Untappd\Schedule::maintain();
		nrd_check( ! wp_next_scheduled( 'update_data_event' ), 'old event still scheduled' );
		nrd_check( wp_next_scheduled( 'nrd_untappd_importer_sync' ) === $when, 'new event not at the old time' );
		nrd_check( 'daily' === wp_get_schedule( 'nrd_untappd_importer_sync' ), 'wrong interval' );
	}
);

nrd_test(
	'7 missing fields cause no PHP errors',
	function () {
		nrd_menu(
			111,
			array(
				array(
					'id'   => 1,
					'name' => 'Bare',
				),
			)
		);
		nrd_sync();
		$GLOBALS['nrd_fake']['menus'][222] = array(
			'menu' => array(
				'id'       => 222,
				'sections' => array(
					array(
						'items' => array(
							array(
								'id'   => 2,
								'name' => 'No section name',
							),
						),
					),
					array( 'name' => 'Empty' ),
				),
			),
		);
		nrd_sync();
		nrd_check( ! $GLOBALS['nrd_errors'], 'PHP errors: ' . implode( '; ', array_slice( $GLOBALS['nrd_errors'], 0, 2 ) ) );
		nrd_check( 1 === nrd_shown( 111 ) && 1 === nrd_shown( 222 ), 'items not imported' );
	}
);

nrd_test(
	'7 requests set a timeout longer than the 5 second default',
	function () {
		nrd_menu( 111, array( 1 ) );
		nrd_sync();
		$timeout = $GLOBALS['nrd_fake']['requests'][0]['args']['timeout'];
		nrd_check( $timeout >= 15 && $timeout <= 60, "timeout is $timeout" );
	}
);

nrd_test(
	'7 two syncs do not overlap',
	function () {
		nrd_menu( 111, array( 1 ) );
		nrd_menu( 222, array( 2 ) );
		$GLOBALS['nrd_fake']['during'] = 'nrd_sync';
		nrd_sync();
		nrd_check( 2 === count( $GLOBALS['nrd_fake']['requests'] ), count( $GLOBALS['nrd_fake']['requests'] ) . ' requests for 2 menus' );
		nrd_check( 1 === count( nrd_posts( 111 ) ), 'an item was created twice' );
		nrd_sync();
		nrd_check( 4 === count( $GLOBALS['nrd_fake']['requests'] ), 'the lock was not released' );
	}
);

nrd_test(
	'7 the API key is not in the page source',
	function () {
		wp_set_current_user( 1 );
		ob_start();
		if ( class_exists( 'NRD_Untappd\\Admin' ) ) {
			NRD_Untappd\Admin::render();
		} else {
			( new Inc\Api\Callbacks\ManagerCallbacks() )->textBoxField(
				array(
					'label_for'   => 'nrdui_untappd_api',
					'classes'     => '',
					'title'       => 'Key',
					'option_name' => 'nrd_untappd_importer',
				)
			);
		}
		$html = ob_get_clean();
		wp_set_current_user( 0 );
		nrd_check( false === strpos( $html, 'FAKE-KEY-0123456789' ), 'the key is printed in the page' );
	}
);

nrd_test(
	'7 an error message that repeats the key is not stored with it',
	function () {
		$GLOBALS['nrd_fake']['menus'][111] = array( 'error' => array( 'detail' => 'Bad key FAKE-KEY-0123456789' ) );
		nrd_sync();
		$stored = wp_json_encode( array( get_option( 'nrd_untappd_importer_status' ), get_option( 'nrd_untappd_importer_history' ) ) );
		nrd_check( false !== strpos( $stored, 'Bad key' ), 'the error was not recorded' );
		nrd_check( false === strpos( $stored, 'FAKE-KEY' ), 'the key was stored in the history' );
	}
);

nrd_test(
	'8 no error_log calls in the plugin',
	function () {
		$dir   = WP_PLUGIN_DIR . '/nrd-untappd-importer';
		$files = array_merge( glob( "$dir/*.php" ), glob( "$dir/inc/*.php" ), glob( "$dir/inc/*/*.php" ), glob( "$dir/inc/*/*/*.php" ), glob( "$dir/templates/*.php" ) );
		foreach ( $files as $file ) {
			nrd_check( ! preg_match( '/\berror_log\s*\(/', file_get_contents( $file ) ), 'error_log in ' . basename( $file ) );
		}
	}
);

nrd_test(
	'9 "Hide from website" survives syncs, and can be undone',
	function () {
		nrd_menu( 111, array( 1, 2 ) );
		nrd_sync();
		$id = nrd_posts( 111, 1 )[0];
		nrd_check( class_exists( 'NRD_Untappd\\Content' ), 'no hide option in this version' );
		wp_set_current_user( 1 );
		$_POST = array(
			'nrd_untappd_item_nonce' => wp_create_nonce( 'nrd_untappd_item' ),
			'post_ID'                => (string) $id,
			'nrd_untappd_hidden'     => '1',
		);
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		$_POST = array();
		nrd_check( 'draft' === get_post_status( $id ), 'hidden item is still shown' );
		nrd_sync();
		nrd_menu( 111, array( 2 ) );
		nrd_sync();
		nrd_menu( 111, array( 1, 2 ) );
		nrd_sync();
		nrd_check( 'draft' === get_post_status( $id ), 'a sync showed the hidden item' );
		wp_publish_post( $id );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'publish',
			)
		);
		nrd_check( 'draft' === get_post_status( $id ), 'publishing overrode "hide"' );
		$_POST = array(
			'nrd_untappd_item_nonce' => wp_create_nonce( 'nrd_untappd_item' ),
			'post_ID'                => (string) $id,
		);
		wp_update_post( array( 'ID' => $id ) );
		$_POST = array();
		wp_set_current_user( 0 );
		nrd_check( 'publish' === get_post_status( $id ), 'unticking did not show it again' );
	}
);

nrd_test(
	'10 an email after three failed syncs, once, and only if switched on',
	function () {
		$GLOBALS['nrd_fake']['menus'][111] = array( '__wp_error' => 'down' );
		foreach ( range( 1, 4 ) as $i ) {
			nrd_sync();
		}
		nrd_check( ! $GLOBALS['nrd_mail'], 'emailed with the setting off' );
		delete_option( 'nrd_untappd_importer_status' );
		update_option( 'nrd_untappd_importer_notify', 1 );
		nrd_sync();
		nrd_sync();
		nrd_check( ! $GLOBALS['nrd_mail'], 'emailed too early' );
		nrd_sync();
		nrd_sync();
		nrd_check( 1 === count( $GLOBALS['nrd_mail'] ), count( $GLOBALS['nrd_mail'] ) . ' emails' );
	}
);

nrd_reset();
printf( "\n%d passed, %d failed\n", $GLOBALS['nrd_results']['pass'], $GLOBALS['nrd_results']['fail'] );
if ( $GLOBALS['nrd_results']['fail'] ) {
	WP_CLI::halt( 1 );
}
