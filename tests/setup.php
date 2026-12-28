<?php
/**
 * Test data, saved before the plugin loads: two invented menus on an hourly-style schedule.
 */

defined( 'ABSPATH' ) || exit;

update_option(
	'nrd_untappd_importer',
	array(
		'nrdui_untappd_email' => 'tester@example.test',
		'nrdui_untappd_api'   => 'FAKE-KEY-0123456789',
	)
);
update_option(
	'nrd_untappd_importer_menu',
	array(
		'111' => array(
			'singular_name' => 'Tap',
			'plural_name'   => 'Taps',
			'post_type'     => '111',
		),
		'222' => array(
			'singular_name' => 'Can',
			'plural_name'   => 'Cans',
			'post_type'     => '222',
		),
	)
);
update_option( 'nrd_untappd_importer_schedule', 'daily' );
