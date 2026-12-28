<?php
/**
 * The scheduled sync.
 *
 * @package NRDUntappdImporter
 */

namespace NRD_Untappd;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the WordPress cron event in step with the setting.
 */
class Schedule {

	const HOOK     = 'nrd_untappd_importer_sync';
	const OLD_HOOK = 'update_data_event';

	/**
	 * Adds the hooks.
	 */
	public static function register() {
		add_action( self::HOOK, array( self::class, 'sync' ) );
		add_action( 'init', array( self::class, 'maintain' ), 99 );
	}

	/**
	 * The scheduled run.
	 */
	public static function sync() {
		Sync::run( 'scheduled' );
	}

	/**
	 * The choices, and what they are called.
	 *
	 * @return array
	 */
	public static function intervals() {
		return array(
			'never'      => __( 'Never (only when you press Sync now)', 'NRDUntappedImporter' ),
			'hourly'     => __( 'Every hour', 'NRDUntappedImporter' ),
			'twicedaily' => __( 'Twice a day', 'NRDUntappedImporter' ),
			'daily'      => __( 'Once a day', 'NRDUntappedImporter' ),
			'weekly'     => __( 'Once a week', 'NRDUntappedImporter' ),
		);
	}

	/**
	 * Moves the 1.0.4 event to its new name after an update, then makes sure the event matches
	 * the setting.
	 */
	public static function maintain() {
		$interval = (string) get_option( 'nrd_untappd_importer_schedule', '' );
		$wanted   = 'never' !== $interval && isset( self::intervals()[ $interval ] );

		if ( get_option( 'nrd_untappd_importer_version' ) !== NRDUI_VERSION ) {
			$old = wp_next_scheduled( self::OLD_HOOK );
			// Only ours to move when a schedule was saved; leave it if another plugin listens to it.
			if ( $old && $wanted && ! has_action( self::OLD_HOOK ) ) {
				wp_clear_scheduled_hook( self::OLD_HOOK );
				if ( ! wp_next_scheduled( self::HOOK ) ) {
					wp_schedule_event( $old, $interval, self::HOOK );
				}
			}
			update_option( 'nrd_untappd_importer_version', NRDUI_VERSION );
		}

		$current = wp_get_schedule( self::HOOK );
		if ( $current && ( ! $wanted || $current !== $interval ) ) {
			wp_clear_scheduled_hook( self::HOOK );
			$current = false;
		}
		if ( $wanted && ! $current ) {
			wp_schedule_event( time(), $interval, self::HOOK );
		}
	}
}
