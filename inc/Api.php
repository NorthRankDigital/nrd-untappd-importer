<?php
/**
 * The Untappd for Business API.
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads from Untappd and checks every answer before it is used.
 */
class Api {

	const BASE    = 'https://business.untappd.com/api/v1/';
	const TIMEOUT = 20;

	/**
	 * The saved login.
	 *
	 * @return array { email, key }
	 */
	public static function credentials() {
		$options = (array) get_option( 'nrd_untappd_importer', array() );
		return array(
			'email' => isset( $options['nrdui_untappd_email'] ) ? (string) $options['nrdui_untappd_email'] : '',
			'key'   => isset( $options['nrdui_untappd_api'] ) ? (string) $options['nrdui_untappd_api'] : '',
		);
	}

	/**
	 * Removes the key from text that will be stored or shown.
	 *
	 * @param string $text Any message.
	 * @return string
	 */
	public static function redact( $text ) {
		$login = self::credentials();
		$text  = sanitize_text_field( (string) $text );
		if ( '' !== $login['key'] ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic sign-in.
			$text = str_replace( array( $login['key'], base64_encode( $login['email'] . ':' . $login['key'] ) ), '[hidden]', $text );
		}
		return mb_substr( $text, 0, 200 );
	}

	/**
	 * One GET request.
	 *
	 * @param string $path Path under the API address.
	 * @return array|WP_Error The decoded answer.
	 */
	public static function get( $path ) {
		$login = self::credentials();
		if ( strlen( $login['email'] ) < 8 || strlen( $login['key'] ) < 8 ) {
			return self::failed( __( 'Enter your Untappd email and API key first.', 'NRDUntappedImporter' ) );
		}
		$response = wp_remote_get(
			self::BASE . $path,
			array(
				'timeout' => self::TIMEOUT,
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic sign-in.
				'headers' => array( 'Authorization' => 'Basic ' . base64_encode( $login['email'] . ':' . $login['key'] ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::failed( __( 'Could not reach Untappd.', 'NRDUntappedImporter' ) . ' ' . $response->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( is_array( $data ) && ! empty( $data['error'] ) ) {
			$detail = $data['error'];
			if ( is_array( $detail ) ) {
				$detail = isset( $detail['detail'] ) && is_scalar( $detail['detail'] ) ? $detail['detail'] : '';
			}
			/* translators: %s: the message from Untappd. */
			return self::failed( sprintf( __( 'Untappd said: %s', 'NRDUntappedImporter' ), is_scalar( $detail ) ? $detail : '' ) );
		}
		if ( $code < 200 || $code > 299 ) {
			/* translators: %d: HTTP status code. */
			return self::failed( sprintf( __( 'Untappd answered with error %d.', 'NRDUntappedImporter' ), $code ) );
		}
		if ( ! is_array( $data ) ) {
			return self::failed( __( 'Untappd sent an answer that could not be read.', 'NRDUntappedImporter' ) );
		}
		self::connection( true, '' );
		return $data;
	}

	/**
	 * Records a failed request.
	 *
	 * @param string $message What went wrong.
	 * @return WP_Error
	 */
	private static function failed( $message ) {
		$message = self::redact( $message );
		self::connection( false, $message );
		return new WP_Error( 'nrd_untappd', $message );
	}

	/**
	 * Remembers whether the last request worked.
	 *
	 * @param bool   $ok      Whether it did.
	 * @param string $message Error text.
	 */
	private static function connection( $ok, $message ) {
		update_option( 'nrd_untappd_importer_api_creds', $ok ? 1 : 0 );
		update_option(
			'nrd_untappd_importer_connection',
			array(
				'ok'      => $ok,
				'time'    => time(),
				'message' => $message,
			),
			false
		);
	}

	/**
	 * The menus of the first location.
	 *
	 * @return array|WP_Error Menu ID => name.
	 */
	public static function menus() {
		$locations = self::get( 'locations' );
		if ( is_wp_error( $locations ) ) {
			return $locations;
		}
		if ( empty( $locations['locations'][0]['id'] ) || ! is_scalar( $locations['locations'][0]['id'] ) ) {
			return new WP_Error( 'nrd_untappd', __( 'Untappd has no location for this account.', 'NRDUntappedImporter' ) );
		}
		$answer = self::get( 'locations/' . rawurlencode( $locations['locations'][0]['id'] ) . '/menus' );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$menus = array();
		foreach ( isset( $answer['menus'] ) && is_array( $answer['menus'] ) ? $answer['menus'] : array() as $menu ) {
			if ( isset( $menu['id'] ) && ctype_digit( (string) $menu['id'] ) ) {
				$menus[ (string) $menu['id'] ] = sanitize_text_field( isset( $menu['name'] ) ? $menu['name'] : $menu['id'] );
			}
		}
		if ( ! $menus ) {
			return new WP_Error( 'nrd_untappd', __( 'Untappd has no menus for this account.', 'NRDUntappedImporter' ) );
		}
		return $menus;
	}

	/**
	 * The items of one menu.
	 *
	 * `partial` means something in the answer could not be read, so a missing item proves nothing.
	 * A field Untappd did not send is left out, so the stored value is kept.
	 *
	 * @param string $menu_id Untappd menu ID.
	 * @return array|WP_Error { items: keyed by item ID, partial: bool }
	 */
	public static function items( $menu_id ) {
		$answer = self::get( 'menus/' . rawurlencode( $menu_id ) . '?full=true' );
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$menu = isset( $answer['menu'] ) ? $answer['menu'] : null;
		if ( ! is_array( $menu ) || ! isset( $menu['sections'] ) || ! is_array( $menu['sections'] )
			|| ( isset( $menu['id'] ) && (string) $menu['id'] !== (string) $menu_id ) ) {
			return new WP_Error( 'nrd_untappd', __( 'Untappd sent an incomplete menu.', 'NRDUntappedImporter' ) );
		}

		$items   = array();
		$partial = false;
		foreach ( $menu['sections'] as $section ) {
			if ( ! is_array( $section ) || ! isset( $section['items'] ) || ! is_array( $section['items'] ) ) {
				$partial = true;
				continue;
			}
			foreach ( $section['items'] as $item ) {
				if ( ! is_array( $item ) || empty( $item['id'] ) || ! is_scalar( $item['id'] )
					|| empty( $item['name'] ) || ! is_scalar( $item['name'] ) ) {
					$partial = true;
					continue;
				}
				$clean = array(
					'name'    => (string) $item['name'],
					'section' => isset( $section['name'] ) && is_scalar( $section['name'] ) ? (string) $section['name'] : '',
				);
				foreach ( array( 'description', 'style', 'abv' ) as $field ) {
					if ( array_key_exists( $field, $item ) ) {
						$clean[ $field ] = is_scalar( $item[ $field ] ) ? (string) $item[ $field ] : '';
					}
				}
				if ( array_key_exists( 'containers', $item ) ) {
					$names = array();
					foreach ( is_array( $item['containers'] ) ? $item['containers'] : array() as $container ) {
						if ( isset( $container['name'] ) && is_scalar( $container['name'] ) ) {
							$names[] = (string) $container['name'];
						}
					}
					$clean['containers'] = implode( ', ', $names );
				}
				$items[ (string) $item['id'] ] = $clean;
			}//end foreach
		}//end foreach
		return array(
			'items'   => $items,
			'partial' => $partial,
		);
	}
}
