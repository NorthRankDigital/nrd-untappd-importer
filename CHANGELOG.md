# Changelog

## 1.1.0-beta1

A test version. Updating from 1.0.4 needs no setup: menus, items, categories, login and schedule are kept.

### Fixed
- A beer that left a menu and came back could be imported a second time. The same item is now published again.
- Syncing turned items added by hand into drafts. Items without an Untappd ID are now never changed.
- An empty, broken or partial answer from Untappd could take the menu off the website.
- Any signed-in user could run the connection test, menu list and sync actions.
- One menu failing stopped the menus after it.
- Missing fields in an answer caused PHP errors.
- Generic internal names could clash with other plugins.
- The API key was printed in the settings page.
- Messages were written to the PHP error log.

### Changed
- One screen instead of four: status, menus, history and settings.
- A sync that would remove most of a menu waits for you to apply it.
- Deleting the plugin keeps items you added by hand.
- Requests to Untappd wait up to 20 seconds, and two syncs can't run at once.

### New
- "Hide from website" on an item. Syncs respect it.
- A list of items that exist twice, with a button to move the extra copies to the Trash.
- Optional email to the site admin when scheduled syncs keep failing.

## 1.0.4
- Update, create and unpublish items instead of deleting and creating them again.
