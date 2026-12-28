# Untappd Menu Importer WordPress Plugin

## Description

The Untappd Menu Importer is a WordPress plugin designed to seamlessly integrate your Untappd business account with your WordPress site. This plugin imports menu items from Untappd and creates corresponding custom post types on your WordPress site. It can sync hourly, twice daily, daily, weekly, or only when you ask.

## Disclaimer
- **Does not have shortcodes**
- **Only creates custom post types** (your theme or page builder shows them)

## Installation

1. Upload the plugin to `/wp-content/plugins/nrd-untappd-importer/` (the folder name matters).
2. Activate it on the Plugins screen.
3. Open **Untappd Import** in the admin menu.

## Usage

Everything is on the **Untappd Import** screen.

1. Under **Settings**, enter your Untappd email and read-only API key, choose how often to sync, and save.
2. Press **Get menu list from Untappd**, then add a menu and give its items a name (one and several).
3. Press **Sync now**.

What a sync does:

- Items on the Untappd menu are created or updated and published. Published means shown on your website.
- Imported items that left the menu become drafts. When they return, the same item is published again.
- Items you added by hand (no Untappd Item ID) are never changed. Typing an Untappd Item ID into an item hands it to the importer.
- **Hide from website** (in the box beside an item) keeps it a draft whatever Untappd says. Moving an imported item to the Trash does not: the next sync creates it again.
- If Untappd answers with an error or only part of a menu, nothing is taken down and you see a warning.
- If a sync would remove most of a menu, it waits until you press **Apply this change**.

The settings can also email the site admin when scheduled syncs keep failing.

Scheduled syncs use WordPress cron, which runs when someone visits the site.

Deleting the plugin removes the imported items and the settings. Items added by hand stay in the database.

## Updates

The plugin updates itself from the `main` branch of this repository. While you test a beta, leave automatic updates off for this plugin.

## Developing

`tests/run.sh` runs the tests in a throwaway WordPress with Docker and a fake Untappd API. `phpcs.xml.dist` holds the coding standard (WordPress and PHPCompatibilityWP).

## Requirements

- WordPress 6.5.5 or higher, PHP 7.4 or higher.
- An Untappd business account with API access.

## Support

For any issues or questions, please open an issue on the [GitHub repository](https://github.com/NorthRankDigital/nrd-untappd-importer/issues).

## License

This plugin is open-source software licensed under the [GNU General Public License v2.0](https://www.gnu.org/licenses/old-licenses/gpl-2.0.en.html).
