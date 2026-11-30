# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.13] - 2026-11-30

### Changed
- Pausing a hook moves its scheduled events out of the cron array (`wp_unschedule_event()`) into the `oli_cj_paused_events` option; resuming schedules them again with their arguments and recurrence (`wp_schedule_event()` / `wp_schedule_single_event()`). An overdue recurring event resumes on its next slot. If an event cannot be scheduled again (its custom schedule was deleted), the hook stays paused and the event is kept.
- Removed the `PHP_INT_MIN` guard callback on paused hooks and every `remove_all_actions()` call. Callbacks attached to a paused hook are never added, removed, or changed, so firing the action outside of cron still works.
- A `pre_schedule_event` filter keeps new schedules of a paused hook in the paused store (de-duplicated, at most 100 per hook) instead of the cron array. `pre_clear_scheduled_hook` and `pre_unschedule_hook` are observed without changing their result, so a hook its owner clears is not brought back on resume.
- Paused events are listed on the Cron Events screen, in the CSV/JSON exports, and in `wp oli-cron list` with the Paused status. Paused rows offer Resume and Delete; bulk delete works on them.
- Deactivation puts paused events back in the cron array and keeps the paused-hook list; activation pauses them again. Uninstall puts back paused events of hooks the plugin did not create.
- JSON import pauses the imported hooks in addition to the existing ones instead of replacing the list.
- Callback source detection normalizes both sides with `wp_normalize_path()`, compares against trailing-slashed directories (so `wp-includes-foo` cannot match `wp-includes`), uses `plugin_basename()` for plugin files (symlink-aware), and checks every theme root of the active theme.
- `uninstall.php` loads its helpers with `plugin_dir_path( __FILE__ )`.

### Fixed
- Upgrade from 0.2.12 moves the events of already paused hooks out of the cron array, without fatals on malformed stored data.

## [0.2.12] - 2026-11-24

### Removed
- PHP cron events feature entirely (stored PHP executed via `eval()`, admin UI, import/export of PHP code, capability, filters, and related hooks).
- On upgrade from earlier versions, scheduled PHP event hooks are unscheduled, `oli_cj_php_events` / legacy options are deleted, and `oli_cj_manage_php_events` is removed from roles without fatals.
- JSON import silently skips rows with `type: php`.

### Fixed
- `Oli_CJ_Logger::create_table()` now uses a dbDelta-compatible `CREATE TABLE` (no `IF NOT EXISTS`, two spaces after `PRIMARY KEY`, one field per line, `$wpdb->prefix` table name, `$wpdb->get_charset_collate()`).
- Admin screens for schedules, logs, and settings check `current_user_can( 'manage_options' )` before rendering or acting.
- Capability is verified before any admin action, including import handling for unauthorized users.

### Security
- Re-audited every `$_GET` / `$_POST` / `$_REQUEST` / `$_FILES` use: nonce verification and capability checks before actions, sanitize on input, escape on output.

## [0.2.10] - 2026-10-27

### Sécurité
- Chaque valeur de requête est lue seulement après une vérification de nonce et de capacité, sans aucun `phpcs:ignore` sur le nonce, l'échappement ou les entrées.
- Liste des événements : filtres, recherche et tri exigent le nonce `oli_cj_list_nonce` (champ du formulaire, liens de vues, redirections). Une URL de liste sans nonce valide est redirigée une fois vers la même page avec un nonce neuf, sans les filtres.
- Lien « Modifier » signé pour l'événement (nonce `oli_cj_view_event_*` lié à hook|timestamp|sig) ; sans lien valide, l'écran d'édition répond 403.
- Messages d'état après redirection signés (`oli_cj_notice_nonce`).
- Actions et suppression groupée : nonces vérifiés avant de lire la page et l'action ; les valeurs de l'action sont lues après la vérification.
- Formulaires d'ajout et de modification : le nonce est vérifié dans `parse_event_form()` avant tout champ. Le code des événements PHP est lu via `filter_input()` (tel que saisi, toujours réservé à la capacité PHP et signé HMAC).
- Écrans Planifications et Réglages : `current_user_can( 'manage_options' )` ajouté au traitement du formulaire.

### Modifié
- Requêtes du journal : chaînes SQL fixes entièrement préparées avec `%i` (plus de fragments assemblés).
- Échappement tardif des libellés d'actions de ligne ; export JSON via `wp_send_json()`.
- Tests PHPUnit : nonces de la liste, lien d'édition lié à l'événement, messages signés, requêtes du journal, absence d'ignores de sécurité.

## [0.2.9] - 2026-10-27

### Fixed
- JSON import runs on `admin_init` instead of during the Cron Settings render: missing or invalid `oli_cj_import` nonce and missing `manage_options` end with HTTP 403 and no change; a valid import redirects (302) without "Cannot modify header information" warnings
- PHP-event rules for import are unchanged (PHP rows and PHP hook pause state need the PHP capability)

## [0.2.8] - 2026-10-27

### Security
- Editing an event checks whether the old event is a PHP event and requires the PHP capability; editing onto an existing PHP hook is refused too
- The edit-form nonce is bound to the edited event (hook, timestamp, signature)
- Pause, resume, bulk delete, JSON/CSV export, and import skip or refuse PHP events for users without the capability
- PHP event rows, counts, filters, and the edit view (including stored code) are hidden from users without the capability; the edit view answers HTTP 403

### Fixed
- Bulk delete runs on admin_init: invalid nonce returns HTTP 403, success redirects
- The eval() warning uses `Oli_CJ_PHP_Events::can_use_php_events()` and is hidden when DISALLOW_FILE_EDIT/DISALLOW_FILE_MODS is set, the feature is disabled, or the user lacks the capability
- Uninstall removes `oli_cj_manage_php_events` from every role on every site

### Removed
- Undocumented `oli_cj_user_can_manage_php_events` filter (redundant with `oli_cj_php_events_capability` and able to bypass the DISALLOW_FILE_* checks)

## [0.2.7] - 2026-10-27

### Security
- PHP events require the dedicated `oli_cj_manage_php_events` capability (granted to administrators by default; filter `oli_cj_php_events_capability`)
- PHP events can be disabled with `OLI_CJ_DISABLE_PHP_EVENTS` (alias `OLI_CJ_DISALLOW_PHP_EVENTS`) or the `oli_cj_php_events_disabled` filter; the form is hidden and already-scheduled events will not execute
- On a multisite network only a super administrator may manage PHP events

### Added
- FAQ note that leftover standard events created before 0.2.6 may remain after uninstall
- PHPUnit coverage for the PHP-event capability, nonce checks, and the disable switch

## [0.2.6] - 2026-10-27

### Fixed
- Uninstall unschedules only events this plugin created (new hooks, PHP events, and URL events)
- Existing cron events that were edited, imported, or paused are left in place; pausing is cleared so they run again
- URL events use `wp_safe_remote_get()` so private and local destinations are rejected

## [0.2.5] - 2026-10-26

### Added
- Plugin header now declares `Domain Path: /languages`
- Stored log error messages stay in English; known plugin messages are translated when the logs screen displays them
- Regenerated `languages/oli-cron-jobs.pot` for all current translatable strings

## [0.2.4] - 2026-10-26

### Fixed
- Admin notices use the `oli_cj_message` query arg so WordPress no longer strips the import confirmation
- Late, missed, and paused row tints use higher specificity so WP striped rows do not override them
- Log timestamps are formatted with `wp_date()` and the site `date_format` / `time_format`

## [0.2.3] - 2026-10-26

### Fixed
- Status badges meet WCAG AA contrast (≥ 4.5:1) on admin backgrounds and include Dashicons so status is not color-only
- Event list filters, row checkboxes, and the import file field have accessible labels
- Alternate WP-Cron "Off" uses a neutral color instead of success green
- Empty logs explain retention and disable Clear All Logs; empty search results name the query
- Hook and callback columns wrap on `_` / `->` and use wider widths
- DISABLE_WP_CRON and overdue admin notices are merged into one dismissible notice

## [0.2.2] - 2026-10-26

### Fixed
- The hidden Edit Cron Event screen now sets `$title` (and `admin_title`) on `load-{hook}` so `admin-header.php` never calls `strip_tags(null)` on PHP 8.4

### Changed
- `CHANGELOG.md` is included in the plugin ZIP again

## [0.2.1] - 2026-10-26

### Security
- PHP events refuse to execute, including from WP-Cron, when `DISALLOW_FILE_EDIT` or `DISALLOW_FILE_MODS` is defined. The constants are checked independently of `can_execute()`
- PHP events run through `eval()` after an HMAC-SHA256 integrity check and require `edit_files` to manage. Temporary-file includes were removed
- CSV export prefixes cells that start with `=`, `+`, `-`, `@`, a tab, or a carriage return

### Fixed
- PHP 8.4: `fputcsv()` is called with delimiter, enclosure, and escape; the hidden edit screen no longer passes `null` to `add_submenu_page()`
- Saving an edited event redirects on `admin_init` before output, so headers are not already sent and the success notice appears
- A missing or invalid nonce returns HTTP 403 instead of 500
- A PHP event that throws reports failure instead of success
- A URL event without a hook name shows a validation message
- The custom-event filter label is now "Custom events" instead of "Custom (0)"
- Uninstall deletes the `oli_cj_spawn_test` transient and unschedules the plugin's own events

### Added
- PHPUnit coverage for file-edit execution blocks, CSV formula escaping, and eval/HMAC execution

## [0.2.0] - 2026-10-26

### Added
- PHP cron events with `edit_files` capability checks and respect for `DISALLOW_FILE_EDIT` / `DISALLOW_FILE_MODS`
- HMAC integrity hashes for stored PHP (and URL) events
- Next run display in the site timezone and in UTC
- List filters for all events, events with no action, core, custom, and PHP
- Late and missed status (10-minute overdue window)
- WP-Cron status panel, same-site spawn test, and `ALTERNATE_WP_CRON` warning
- CSV export of the event list
- PHPUnit tests for event CRUD, run-now, pause, and PHP integrity

### Changed
- Author URI is now https://github.com/olivierbigras
- Admin notices appear only on this plugin's screens
- Add/edit datetime fields use the site timezone
- PHPCS standard is WordPress-Extra

### Removed
- `load_plugin_textdomain()` (WordPress.org loads translations automatically)
- The incomplete `all` action logger that could recurse in admin

### Fixed
- Admin action handler no longer intercepts unrelated `action` query arguments

## 2026-10-23

### Changed
- composer.json: author email set to oli@olivierbigras.com
- composer.json: package renamed from bigrat95/ to olivierbigras/

## [0.1.4] - 2026-10-21

### Fixed
- Removed the `all` action used to block paused hooks. `get_option()` fired `pre_option_*` then `all` again, which recursed until every wp-admin screen returned HTTP 500
- Paused hooks are blocked at execution time: each paused hook gets a `PHP_INT_MIN` callback that removes remaining actions
- Plugin options are cached in a static array, with a re-entry guard around `get_option()`
- URL event handlers are registered immediately instead of on `init` priority 1 from inside `init` priority 10

### Added
- PHPUnit / WP-CLI test that `wp cron event run` on a URL event performs an HTTP request and writes a log row
- `.distignore` and `.gitattributes` `export-ignore` rules so development files stay out of the WordPress.org ZIP

## [0.1.3] - 2026-10-21

### Removed
- PHP event creation, editing, import, and execution
- All `eval()` / `create_function()` usage

### Changed
- Only standard hook events and URL events can be created
- Stored PHP events from earlier versions stay listed and keep their option data

## [0.1.2] - 2026-10-21

### Changed
- Extracted the add/edit event-type scripts into `assets/js/admin.js`
- Replaced inline confirm dialogs and color styles with classes and CSS
- Documented Site Health spawn checks and opt-in URL events in `readme.txt`

### Added
- Versioned upgrade routine and uninstall cleanup

### Fixed
- Sanitized imported schedules, paused hooks, event hooks, and URLs

## [0.1.1] - 2026-10-19

### Added
- Edit event UI, export/import, advanced filters, and callback source detection

## [0.1.0] - 2026-10-19

### Added
- Initial release of Oli Cron Jobs

[0.2.9]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.9
[0.2.8]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.8
[0.2.7]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.7
[0.2.6]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.6
[0.2.5]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.5
[0.2.4]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.4
[0.2.3]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.3
[0.2.2]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.2
[0.2.1]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.1
[0.2.0]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.2.0
[0.1.4]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.1.4
[0.1.3]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.1.3
[0.1.2]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.1.2
[0.1.1]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.1.1
[0.1.0]: https://github.com/olivierbigras/Oli-cron-jobs/releases/tag/0.1.0
