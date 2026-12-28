<?php
/**
 * A fake Untappd for Business API. Nothing leaves the machine.
 */

defined( 'ABSPATH' ) || exit;

$GLOBALS['nrd_fake'] = array(
	'menus'    => array(),
	'requests' => array(),
	'during'   => null,
);

function nrd_fake_item( $id, $name = null, array $extra = array() ) {
	return array_merge(
		array(
			'id'          => $id,
			'name'        => $name ? $name : "Invented Beer $id",
			'description' => "About beer $id",
			'style'       => 'Pale Ale',
			'abv'         => '5.0',
			'containers'  => array( array( 'name' => 'Pint' ), array( 'name' => 'Half' ) ),
		),
		$extra
	);
}

/** A normal menu answer holding the given item ids (or full items). */
function nrd_fake_menu( $menu_id, array $items ) {
	$full = array();
	foreach ( $items as $item ) {
		$full[] = is_array( $item ) ? $item : nrd_fake_item( $item );
	}
	return array(
		'menu' => array(
			'id'       => (int) $menu_id,
			'name'     => "Menu $menu_id",
			'sections' => array(
				array(
					'name'  => 'On Draft',
					'items' => $full,
				),
			),
		),
	);
}

add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( false === strpos( $url, 'business.untappd.com' ) ) {
			return new WP_Error( 'blocked', 'No outside requests in tests' );
		}
		$GLOBALS['nrd_fake']['requests'][] = array(
			'url'  => $url,
			'args' => $args,
		);
		$during                            = $GLOBALS['nrd_fake']['during'];
		if ( $during ) {
			$GLOBALS['nrd_fake']['during'] = null;
			$during();
		}
		$code = 200;
		if ( preg_match( '#/menus/(\d+)\?#', $url, $m ) ) {
			$answer = isset( $GLOBALS['nrd_fake']['menus'][ $m[1] ] ) ? $GLOBALS['nrd_fake']['menus'][ $m[1] ] : nrd_fake_menu( $m[1], array() );
		} elseif ( preg_match( '#/locations/\d+/menus#', $url ) ) {
			$answer = array(
				'menus' => array(
					array(
						'id'   => 111,
						'name' => 'Draft list',
					),
					array(
						'id'   => 222,
						'name' => 'Can list',
					),
				),
			);
		} elseif ( preg_match( '#/locations$#', $url ) ) {
			$answer = array( 'locations' => array( array( 'id' => 9 ) ) );
		} else {
			$answer = array( 'current_user' => array( 'id' => 1 ) );
		}
		if ( isset( $answer['__wp_error'] ) ) {
			return new WP_Error( 'http_request_failed', $answer['__wp_error'] );
		}
		if ( isset( $answer['__code'] ) ) {
			$code = $answer['__code'];
		}
		return array(
			'headers'  => array(),
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'body'     => isset( $answer['__body'] ) ? $answer['__body'] : wp_json_encode( $answer ),
			'cookies'  => array(),
		);
	},
	10,
	3
);
