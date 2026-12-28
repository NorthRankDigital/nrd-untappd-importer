<?php
/**
 * Bringing menus into WordPress.
 *
 * The rule behind it all: an item with an Untappd ID was imported and is kept up to date; an item
 * without one was added by hand and is never touched. Published means shown on the website.
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

defined( 'ABSPATH' ) || exit;

/**
 * The sync, its lock, its record and the duplicate clean-up.
 */
class Sync {

	const LOCK       = 'nrd_untappd_importer_lock';
	const LOCK_LIFE  = 900;
	const STATUSES   = array( 'publish', 'future', 'draft', 'pending', 'private' );
	const HISTORY    = 30;
	const FAIL_LIMIT = 3;

	/**
	 * Syncs menus, one after another. One menu failing does not stop the rest.
	 *
	 * @param string $trigger `manual` or `scheduled`.
	 * @param array  $only    Menu IDs; empty for all.
	 * @param string $confirm Fingerprint of a held change the user said yes to.
	 * @return array|null Menu ID => { result, message }, or null when another sync is running.
	 */
	public static function run( $trigger, array $only = array(), $confirm = '' ) {
		$menus = Plugin::menus();
		if ( $only ) {
			$menus = array_intersect_key( $menus, array_flip( $only ) );
		}
		if ( ! $menus ) {
			return array();
		}
		$token = self::lock();
		if ( ! $token ) {
			return null;
		}
		$results = array();
		try {
			foreach ( $menus as $menu_id => $menu ) {
				$menu_id = (string) $menu_id;
				if ( function_exists( 'set_time_limit' ) ) {
					// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- a big menu takes a while.
					@set_time_limit( 300 );
				}
				try {
					$result = self::sync_menu( $menu_id, $confirm );
				} catch ( \Throwable $e ) {
					$result = array(
						'result'  => 'failed',
						/* translators: %s: error message. */
						'message' => Api::redact( sprintf( __( 'The sync stopped with an error: %s', 'NRDUntappedImporter' ), $e->getMessage() ) ),
					);
				}
				self::record( $menu_id, $menu['plural_name'], $trigger, $result );
				$results[ $menu_id ] = $result;
			}
		} finally {
			self::unlock( $token );
		}//end try
		if ( 'scheduled' === $trigger ) {
			self::notify();
		}
		return $results;
	}

	/**
	 * Applies a held change, if Untappd still sends the same one.
	 *
	 * @param string $menu_id Menu ID.
	 * @param string $hash    Fingerprint shown to the user.
	 * @return array|null As run().
	 */
	public static function confirm( $menu_id, $hash ) {
		return self::run( 'manual', array( (string) $menu_id ), (string) $hash );
	}

	/**
	 * Syncs one menu.
	 *
	 * @param string $menu_id Menu ID, which is also the post type.
	 * @param string $confirm Fingerprint of a confirmed change.
	 * @return array { result: ok|warning|held|failed, message: string, held?: array }
	 */
	private static function sync_menu( $menu_id, $confirm ) {
		if ( ! post_type_exists( $menu_id ) ) {
			return array(
				'result'  => 'failed',
				'message' => __( 'WordPress has no content type for this menu yet. Reload and try again.', 'NRDUntappedImporter' ),
			);
		}
		$answer = Api::items( $menu_id );
		if ( is_wp_error( $answer ) ) {
			return array(
				'result'  => 'failed',
				'message' => rtrim( $answer->get_error_message(), '. ' ) . '. ' . __( 'The menu on your website was left as it is.', 'NRDUntappedImporter' ),
			);
		}
		$items   = $answer['items'];
		$partial = $answer['partial'];
		if ( $partial && ! $items ) {
			return array(
				'result'  => 'failed',
				'message' => __( 'Untappd sent no readable items. The menu on your website was left as it is.', 'NRDUntappedImporter' ),
			);
		}

		$existing = self::imported( $menu_id );
		$shown    = array();
		foreach ( $existing as $item_id => $ids ) {
			foreach ( $ids as $id ) {
				if ( 'publish' === get_post_status( $id ) ) {
					$shown[ $item_id ] = true;
					break;
				}
			}
		}
		$gone = array_diff_key( $shown, $items );

		// An empty menu, or one that takes down most of what is shown, waits for a person.
		if ( ! $partial && $shown && ( ! $items || ( count( $gone ) >= 3 && count( $gone ) * 2 > count( $shown ) ) ) ) {
			$ids = array_map( 'strval', array_keys( $items ) );
			sort( $ids );
			$hash = md5( $menu_id . ':' . implode( ',', $ids ) );
			if ( $confirm !== $hash ) {
				return array(
					'result'  => 'held',
					/* translators: 1: number of items that would go, 2: number shown now. */
					'message' => sprintf( __( 'On hold: this would remove %1$d of the %2$d imported items on your website. Nothing was changed.', 'NRDUntappedImporter' ), count( $gone ), count( $shown ) ),
					'held'    => array(
						'hash'  => $hash,
						'gone'  => count( $gone ),
						'shown' => count( $shown ),
					),
				);
			}
		}

		$count = array(
			'added'   => 0,
			'updated' => 0,
			'back'    => 0,
			'removed' => 0,
			'errors'  => 0,
		);
		foreach ( $items as $item_id => $item ) {
			$item_id = (string) $item_id;
			$copies  = isset( $existing[ $item_id ] ) ? $existing[ $item_id ] : array();
			$primary = $copies ? self::primary( $copies ) : 0;
			$hidden  = (bool) array_filter( $copies, array( Content::class, 'is_hidden' ) );
			$was     = $primary ? get_post_status( $primary ) : '';
			$post_id = self::save_item( $menu_id, $item_id, $item, $primary, $hidden );
			if ( ! $post_id ) {
				++$count['errors'];
				continue;
			}
			if ( ! $primary ) {
				++$count['added'];
			} elseif ( ! $hidden && ! isset( $shown[ $item_id ] ) && 'publish' !== $was ) {
				++$count['back'];
			} else {
				++$count['updated'];
			}
			// Only one copy of an item is shown. Extra copies are listed for the user to clean up.
			foreach ( array_diff( $copies, array( $primary ) ) as $extra ) {
				self::unpublish( $extra );
			}
		}//end foreach
		if ( ! $partial ) {
			foreach ( array_diff_key( $existing, $items ) as $item_id => $ids ) {
				foreach ( $ids as $id ) {
					self::unpublish( $id );
				}
				if ( isset( $shown[ $item_id ] ) ) {
					++$count['removed'];
				}
			}
		}

		/* translators: 1: added, 2: updated, 3: brought back, 4: taken off. */
		$message = sprintf( __( '%1$d added, %2$d updated, %3$d back on the menu, %4$d taken off.', 'NRDUntappedImporter' ), $count['added'], $count['updated'], $count['back'], $count['removed'] );
		if ( $partial ) {
			$message = __( 'Untappd sent only part of the menu, so nothing was taken off.', 'NRDUntappedImporter' ) . ' ' . $message;
		}
		if ( $count['errors'] ) {
			/* translators: %d: number of items. */
			$message .= ' ' . sprintf( __( '%d could not be saved.', 'NRDUntappedImporter' ), $count['errors'] );
		}
		return array(
			'result'  => $partial || $count['errors'] ? 'warning' : 'ok',
			'message' => $message,
		);
	}

	/**
	 * Creates or updates one item.
	 *
	 * @param string $menu_id Menu ID.
	 * @param string $item_id Untappd item ID.
	 * @param array  $item    Cleaned item from Api::items().
	 * @param int    $post_id Existing post, or 0.
	 * @param bool   $hidden  Whether the user hid it from the website.
	 * @return int Post ID, or 0 on failure.
	 */
	private static function save_item( $menu_id, $item_id, array $item, $post_id, $hidden ) {
		$post = array(
			'post_type'   => $menu_id,
			'post_title'  => wp_strip_all_tags( $item['name'] ),
			'post_status' => $hidden ? 'draft' : 'publish',
			'post_author' => 1,
		);
		if ( isset( $item['description'] ) ) {
			$post['post_content'] = wp_kses_post( $item['description'] );
		}
		if ( $post_id ) {
			$post['ID'] = $post_id;
			// A date in the future would schedule the item instead of showing it.
			if ( ! $hidden && get_post_time( 'U', true, $post_id ) > time() ) {
				$post['post_date']     = current_time( 'mysql' );
				$post['post_date_gmt'] = current_time( 'mysql', true );
				$post['edit_date']     = true;
			}
		}
		$saved = $post_id ? wp_update_post( wp_slash( $post ), true ) : wp_insert_post( wp_slash( $post ), true );
		if ( is_wp_error( $saved ) || ! $saved ) {
			return 0;
		}
		update_post_meta( $saved, 'untappd_item_id', wp_slash( $item_id ) );
		foreach ( array( 'style', 'abv', 'containers' ) as $field ) {
			if ( isset( $item[ $field ] ) ) {
				update_post_meta( $saved, $field, wp_slash( $item[ $field ] ) );
			}
		}
		if ( $hidden ) {
			update_post_meta( $saved, Content::HIDDEN, 1 );
		}
		$menu     = Plugin::menus()[ $menu_id ];
		$taxonomy = $menu['singular_name'] . '_category';
		if ( '' !== $item['section'] && taxonomy_exists( $taxonomy ) ) {
			wp_set_object_terms( $saved, array( $item['section'] ), $taxonomy );
		}
		return $saved;
	}

	/**
	 * Takes an item off the website.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function unpublish( $post_id ) {
		if ( in_array( get_post_status( $post_id ), array( 'publish', 'future', 'private' ), true ) ) {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			);
		}
	}

	/**
	 * Imported posts of a menu (those with an Untappd item ID), in any status but Trash.
	 *
	 * @param string $menu_id Menu ID.
	 * @return array Item ID => post IDs, oldest first.
	 */
	public static function imported( $menu_id ) {
		$ids = get_posts(
			array(
				'post_type'        => (string) $menu_id,
				'post_status'      => self::STATUSES,
				'numberposts'      => -1,
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true,
			)
		);
		update_meta_cache( 'post', $ids );
		$found = array();
		foreach ( $ids as $id ) {
			$item_id = (string) get_post_meta( $id, 'untappd_item_id', true );
			if ( '' !== $item_id ) {
				$found[ $item_id ][] = (int) $id;
			}
		}
		return $found;
	}

	/**
	 * Which copy of an item to keep: one with a picture, then one that is shown, then the oldest.
	 *
	 * @param int[] $ids Post IDs, oldest first.
	 * @return int
	 */
	private static function primary( array $ids ) {
		$best  = 0;
		$score = -1;
		foreach ( $ids as $id ) {
			$mine = ( has_post_thumbnail( $id ) ? 2 : 0 ) + ( 'publish' === get_post_status( $id ) ? 1 : 0 );
			if ( $mine > $score ) {
				$best  = $id;
				$score = $mine;
			}
		}
		return $best;
	}

	/**
	 * Items that exist more than once.
	 *
	 * @return array Menu ID => list of { item, keep, extras }.
	 */
	public static function duplicates() {
		$found = array();
		foreach ( Plugin::menus() as $menu_id => $menu ) {
			foreach ( self::imported( $menu_id ) as $item_id => $ids ) {
				if ( count( $ids ) > 1 ) {
					$keep                = self::primary( $ids );
					$found[ $menu_id ][] = array(
						'item'   => (string) $item_id,
						'keep'   => $keep,
						'extras' => array_values( array_diff( $ids, array( $keep ) ) ),
					);
				}
			}
		}
		return $found;
	}

	/**
	 * Moves the extra copies to the Trash. Only ever run when the user asks.
	 *
	 * @return int|null Number of copies moved, or null when a sync is running.
	 */
	public static function cleanup_duplicates() {
		$token = self::lock();
		if ( ! $token ) {
			return null;
		}
		$moved = 0;
		try {
			foreach ( self::duplicates() as $groups ) {
				foreach ( $groups as $group ) {
					$all    = array_merge( array( $group['keep'] ), $group['extras'] );
					$hidden = (bool) array_filter( $all, array( Content::class, 'is_hidden' ) );
					$shown  = in_array( 'publish', array_map( 'get_post_status', $all ), true );
					foreach ( $group['extras'] as $id ) {
						// With the Trash switched off, wp_trash_post() would delete for good.
						if ( EMPTY_TRASH_DAYS ) {
							$moved += wp_trash_post( $id ) ? 1 : 0;
						} else {
							self::unpublish( $id );
						}
					}
					if ( $hidden ) {
						update_post_meta( $group['keep'], Content::HIDDEN, 1 );
						self::unpublish( $group['keep'] );
					} elseif ( $shown && 'publish' !== get_post_status( $group['keep'] ) ) {
						wp_update_post(
							array(
								'ID'          => $group['keep'],
								'post_status' => 'publish',
							)
						);
					}
				}//end foreach
			}//end foreach
		} finally {
			self::unlock( $token );
		}//end try
		if ( $moved ) {
			/* translators: %d: number of copies. */
			self::history( '', 'manual', 'ok', sprintf( _n( '%d extra copy moved to the Trash.', '%d extra copies moved to the Trash.', $moved, 'NRDUntappedImporter' ), $moved ) );
		}
		return $moved;
	}

	/**
	 * Takes the lock. INSERT IGNORE makes it safe against two requests at the same moment.
	 *
	 * @return string The token to release it with, or '' when someone else holds it.
	 */
	private static function lock() {
		global $wpdb;
		$token = time() . ':' . wp_generate_password( 12, false );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock must not be cached.
		$held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM $wpdb->options WHERE option_name = %s", self::LOCK ) );
		if ( '' !== $held && (int) $held < time() - self::LOCK_LIFE ) {
			$wpdb->delete(
				$wpdb->options,
				array(
					'option_name'  => self::LOCK,
					'option_value' => $held,
				)
			);
		}
		$got = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO $wpdb->options (option_name, option_value, autoload) VALUES (%s, %s, 'off')", self::LOCK, $token ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery
		return $got ? $token : '';
	}

	/**
	 * Releases the lock, if it is still ours.
	 *
	 * @param string $token From lock().
	 */
	private static function unlock( $token ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- see lock().
		$wpdb->delete(
			$wpdb->options,
			array(
				'option_name'  => self::LOCK,
				'option_value' => $token,
			)
		);
	}

	/**
	 * The last result of each menu.
	 *
	 * @return array { menus: ID => { time, trigger, result, message, fails, emailed, held } }
	 */
	public static function status() {
		$status          = (array) get_option( 'nrd_untappd_importer_status', array() );
		$status['menus'] = isset( $status['menus'] ) ? (array) $status['menus'] : array();
		return $status;
	}

	/**
	 * Stores the result of one menu.
	 *
	 * @param string $menu_id Menu ID.
	 * @param string $name    Menu name.
	 * @param string $trigger `manual` or `scheduled`.
	 * @param array  $result  From sync_menu().
	 */
	private static function record( $menu_id, $name, $trigger, array $result ) {
		$status = self::status();
		$before = isset( $status['menus'][ $menu_id ] ) ? $status['menus'][ $menu_id ] : array();
		$good   = in_array( $result['result'], array( 'ok', 'warning' ), true );
		$fails  = isset( $before['fails'] ) ? (int) $before['fails'] : 0;
		if ( $good ) {
			$fails = 0;
		} elseif ( 'scheduled' === $trigger ) {
			++$fails;
		}
		$status['menus'][ $menu_id ] = $result + array(
			'time'    => time(),
			'trigger' => $trigger,
			'name'    => $name,
			'fails'   => $fails,
			'emailed' => ! $good && ! empty( $before['emailed'] ),
		);
		update_option( 'nrd_untappd_importer_status', $status, false );
		self::history( $name, $trigger, $result['result'], $result['message'] );
	}

	/**
	 * Adds a line to the history.
	 *
	 * @param string $menu    Menu name.
	 * @param string $trigger `manual` or `scheduled`.
	 * @param string $result  Result word.
	 * @param string $message What happened.
	 */
	private static function history( $menu, $trigger, $result, $message ) {
		$history = (array) get_option( 'nrd_untappd_importer_history', array() );
		array_unshift(
			$history,
			array(
				'time'    => time(),
				'menu'    => $menu,
				'trigger' => $trigger,
				'result'  => $result,
				'message' => $message,
			)
		);
		update_option( 'nrd_untappd_importer_history', array_slice( $history, 0, self::HISTORY ), false );
	}

	/**
	 * Emails the site admin, once, when scheduled syncs keep failing (if switched on).
	 */
	private static function notify() {
		if ( ! get_option( 'nrd_untappd_importer_notify' ) ) {
			return;
		}
		$status = self::status();
		$menus  = Plugin::menus();
		$lines  = array();
		foreach ( $status['menus'] as $menu_id => $menu ) {
			if ( isset( $menus[ $menu_id ] ) && $menu['fails'] >= self::FAIL_LIMIT && empty( $menu['emailed'] ) ) {
				$lines[]                                = $menu['name'] . ': ' . $menu['message'];
				$status['menus'][ $menu_id ]['emailed'] = true;
			}
		}
		if ( ! $lines ) {
			return;
		}
		$sent = wp_mail(
			get_option( 'admin_email' ),
			/* translators: %s: site name. */
			sprintf( __( '[%s] The Untappd menu sync keeps failing', 'NRDUntappedImporter' ), wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES ) ),
			__( 'These menus have not synced for the last few tries:', 'NRDUntappedImporter' ) . "\n\n" . implode( "\n", $lines ) . "\n\n" . admin_url( 'admin.php?page=nrd_untappd_importer' )
		);
		if ( $sent ) {
			update_option( 'nrd_untappd_importer_status', $status, false );
		}
	}
}
