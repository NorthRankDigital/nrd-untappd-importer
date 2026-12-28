<?php
/**
 * Plugin Name: NRD Untappd Importer
 * Plugin URI: https://northrankdigital.com
 * Description: Import menus from Untappd to WordPress.
 * Version: 1.1.0-beta1
 * Author: North Rank Digital
 * Author URI: https://northrankdigital.com
 * License: GPLv2 or later
 * Text Domain: NRDUntappedImporter
 *
 * @package NRDUntappdImporter
 */

/*
 * This program is free software; you can redistribute it and/or modify it under the terms of the
 * GNU General Public License as published by the Free Software Foundation; either version 2 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without
 * even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU
 * General Public License for more details.
 */

defined( 'ABSPATH' ) || exit;

// A second copy (for example one uploaded under another folder name) must not break the site.
if ( defined( 'NRDUI_PATH' ) ) {
	return;
}

define( 'NRDUI_PATH', plugin_dir_path( __FILE__ ) );
define( 'NRDUI_URL', plugin_dir_url( __FILE__ ) );
define( 'NRDUI_NAME', plugin_basename( __FILE__ ) );
define( 'NRDUI_VERSION', '1.1.0-beta1' );

require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/plugin-update-checker/plugin-update-checker.php';

YahnisElsts\PluginUpdateChecker\v5\PucFactory::buildUpdateChecker(
	'https://github.com/NorthRankDigital/nrd-untappd-importer',
	__FILE__,
	'nrd-untappd-importer'
);

register_activation_hook( __FILE__, array( NRD_Untappd\Plugin::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( NRD_Untappd\Plugin::class, 'deactivate' ) );

NRD_Untappd\Plugin::register();
