# Rollback: Performant Dealer Applications

For site owners and the people who support them. Each claim names the code that makes it, so a change to that code shows here too.

## Before you update or remove the plugin

Take a database backup first (your host's backup tool, or a backup plugin). WordPress's own Tools → Export does **not** include the plugin's applications table, so it is not a backup of them.

## Going back to an earlier zip

- **0.1.0 is the first release.** There is no earlier zip to go back to. If a later release causes trouble, install the version you had before it.
- Going back to an older version does not undo database changes. The version number is stored in the `perfda_db_version` option. A newer release may raise it; an older release never lowers it and does not run migrations it does not know about (`src/Lifecycle.php`, `maybe_upgrade()`). So if a newer release changed the applications table, restore the backup you took before the update instead of only swapping the zip.

## Deactivate or delete: what happens

**Deactivate** (Plugins screen) stops the plugin, and keeps all data:

- The daily retention run is unscheduled, so declined applications are no longer deleted (`src/Lifecycle.php`, `deactivate()`).
- The plugin is not loaded. `[perfda_form]` shows as plain text on your pages, the Dealer application block shows nothing on the front end, and the list and settings screens are gone.
- No emails are sent and no approvals can be made.
- Tools → Export and Erase Personal Data do **not** cover the applications while the plugin is deactivated, because the exporter and eraser are not registered (`src/Privacy.php`). Reactivate the plugin before answering a data request.
- Approved users keep their trade role. The plugin does not remove roles when it is deactivated.

**Delete** (Plugins screen, after deactivating) runs `uninstall.php` on every site of a network.

| Item | Removed when "Keep data when the plugin is deleted" is not ticked | Removed when it is ticked |
| --- | --- | --- |
| Applications table `{prefix}perfda_applications` | yes | no |
| Options `perfda_db_version`, `perfda_form_key`, `perfda_owner_email`, `perfda_retention_days`, `perfda_trade_roles`, `perfda_keep_data`, `perfda_log` | yes | no |
| Scheduled events on `perfda_retention` | yes | yes |
| Transients `perfda_rl_*` (rate limits) and `perfda_retention_lock` | yes | yes |
| Transients `perfda_r_*` (form answers, 10 minutes) | yes | yes |
| Transients `perfda_notice_*` (list messages, 5 minutes) | no: they expire on their own within 5 minutes | no |
| WordPress users, roles and billing fields created by approval | no | no |

Notes:

- "Keep data" is read at delete time, so tick it before you press Delete. Once the data is gone it cannot be restored from the plugin.
- On PHP older than 8.0, uninstall returns early and leaves everything in place (`uninstall.php`).
- Deleting the plugin does not remove the customers it created. They are the store's accounts; remove them in Users if you want them gone.

## Checking the rollback

- After deactivating: `[perfda_form]` text appears on a test page, and the Plugins screen shows the plugin as inactive.
- After deleting with "keep data" ticked: the applications list is still in the database; reinstalling the plugin shows the old applications again.
- After deleting without it: the table and the options are gone (`wp db query "SHOW TABLES LIKE '%perfda_applications'"` returns nothing).
