# BC Todo – 0.4.4

Drupal 11 prototype for Bellcom's intranet. BC Todo is independent of BC Support.
No production data migration, Google Tasks, or Facebook integration.

## Enable on development only

```bash
vendor/bin/drush en bc_todo -y
vendor/bin/drush cr
```

Open `/todo` as a user with **use bc todo**. Assign this permission only to
employee roles, not authenticated users generally or customer roles.
Shared lists can be read and edited by every user with the permission.
Private lists can be read and edited only by the owner (or users who have
both **use bc todo** and **manage bc todo**).

The first version supports private/shared lists, quick entry, priority,
tags, due dates, notes, search, sorting, completion, reopening and deletion.
The UI is a compact workspace inspired by the Bellcom intranet with tabs, quick create, inline tags, note toggles, relative deadlines, and task flyout menus (edit, edit note, priority, move to list, transfer to user, delete). Use `+2 Kontrol #drift @5d`
for quick entry. Click a tag to filter, click the active tag again or use the clear button / “Alle tags” to remove the tag filter. Search is independent. The list uses compact rows; HTTP and HTTPS URLs in both task titles and notes are rendered as safe clickable links. A subtle hover highlight spans the entire task row; double-click the row to edit, except on links or other interactive controls. The filter toolbar, list tabs and action menus use the same compact control sizing as the task rows. Existing content is not changed.

## List management (0.4.0)

Run `drush updb` and `drush cr` when upgrading. The update adds a
unique assignment table and the manual task ordering field; no existing
list or task data is removed.

- The active tab has a list menu. Owners and BC Todo administrators can
  rename/delete lists, change shared/private visibility, assign an eligible
  user and clear completed tasks (destructive operations require confirmation).
- Shared means authenticated users with BC Todo access, not public internet.
  One active eligible Drupal user can be assigned to at most one shared list;
  an assignment selects that list by default at /todo without changing ownership.
  Making a list private or deleting it releases the assignment.
- Combine independent priority and title sorting with one date criterion
  (no date, deadline, creation date, or modification date). The selected date
  ranks first, then priority (if enabled) within that date, then title if
  enabled. Deadlines sort earliest first (missing dates last); creation and
  modification sort newest first and group by calendar day in the active
  time zone when combined with priority. Manual order resets all three criteria.
  Drag/drop or Flyt op/Flyt ned in the task menu persists manual order within
  open/completed groups and is disabled with active sorting, search or tag
  filtering. View sort and completion settings are saved per list and user
  in the current browser; older preferences remain supported.
- Export all tasks in accessible lists as CSV or iCalendar (VTODO).
  RSS is only available for shared lists and requires an authenticated Drupal
  session with BC Todo permission. No anonymous publication.

## Task duration (0.4.5)

Tasks can include an estimated duration of up to six hours. Enter time as
**H.MM**, e.g. `0.15` (15 minutes), `0.45` (45 minutes) or `1.00`
(one hour). This is **hours and minutes**, not decimal hours. Blank means
no estimate. Durations above `6.00` and invalid minute values are rejected.

The rounded duration indicator appears immediately before the deadline.
When a deadline is present, the duration badge inherits its relative-date
colors (overdue, today, tomorrow). The time is saved in integer minutes
(`duration_minutes`) rather than floating point hours.

Deploy with a database backup, `drush updb -y` and `drush cr`.
Update 11003 adds a default-zero column to existing tasks; no existing task
data is deleted. CSV exports now include `Tid`. The CSV importer accepts
both the old eight-column Faciendo format and the nine-column format with
time, in addition to legacy myTinyTodo exports. Legacy tasks get a zero
duration unless the user edits them.

## CSV import

Use **Importér CSV** in the selected list's action menu. It accepts both the
original myTinyTodo format (`Completed,Priority,Task,Notes,Tags,Due,DateCreated,DateCompleted`)
and Faciendo's semicolon-delimited CSV export. A 2 MB / 1000-task limit,
strict header/field validation and a transactional import prevent partial
imports. Existing tasks are never overwritten or deleted. Historical
creation and completion times are retained when present; Faciendo's CSV
does not export its completion timestamp, so a completed imported task
uses its last-change timestamp as fallback. A second import of the same
file will append duplicates, so confirm the destination before importing.

The API route is `POST /todo/api/lists/{id}/import`; it requires the
existing BC Todo permission, a Drupal CSRF request-header token and a
multipart `file` upload. Deployment requires `drush cr` (no schema update).

## List tab order (0.4.4)

Each Drupal user can reorder visible list tabs by drag-and-drop or using
“Flyt fane til venstre/højre” in the active tab menu. The order is stored
per user in the database, including for shared lists, so one user's order
does not change another user's layout. Task ordering and list assignments
are unaffected.

After deployment run `drush updb` followed by `drush cr` to install the
new `bc_todo_tab_order` table. Reordering cannot work before this update.

## Upstream reuse

Pinned release: [myTinyTodo v1.8.7](https://github.com/maxpozdeev/mytinytodo/releases/tag/v1.8.7).

- `upstream/MTTSmartSyntax.php`: adapted from `src/includes/smartsyntax.php`
  (upstream blob 5d718bdc8c575578ec405991e9733295c432d6bf).
  Namespaced; minimal language/config/date helpers replace global runtime;
  relative periods have a bound, dates use calendar arithmetic and
  month rollover is corrected. The original filter wrapper is omitted.
- `upstream/mytinytodo_api.js`: from `src/content/mytinytodo_api.js`.
  The `addList` payload is extended with the shared flag and the Bellcom transfer action is added. The driver is also wrapped in a local jQuery scope for Drupal noConflict compatibility.
  The Drupal behavior uses supported methods through the existing driver.
- Original copyright and GPL-2.0-or-later license are retained.

The standalone login, setup, export, backup, update, and direct PHP
entry points of myTinyTodo are deliberately not imported. Drupal handles
the routes, session, permissions, CSRF header validation and database.
The upstream parser has no HTTP action and is loaded only by the controller.
Task text is rendered as DOM text, not raw HTML.

## Transfer to a user

The transfer menu lists other active Drupal users with **use bc todo**.
The server rechecks both the source task and the recipient on every transfer.
An eligible user's private **Modtagne opgaver** list is created on first
transfer and reused thereafter. The task is moved, not copied; its ID,
priority, due date, note, tags and completion state are preserved.
The source user loses access unless they have the normal manager permission.
No email notification is sent. No recipient private lists or emails are exposed.

## Not yet implemented

Employee-specific list assignment/ACLs beyond private/shared, list
rename/deletion, manual task reordering, subtasks, recurring
tasks, alerts, support case links, and migration from the old intranet.
The older Drupal smart syntax with slash delimiters is not yet ported.
Tags are CSV for the prototype; a normalized tag model and UUID mapping
can be added before migration. No migration of old users or tasks has run.

## Tests

```bash
find web/modules/custom/bc_todo -type f \( -name '*.php' -o -name '*.install' -o -name '*.module' \) -print0 | xargs -0 -n1 php -l
node --check web/modules/custom/bc_todo/js/board.js
node --check web/modules/custom/bc_todo/upstream/mytinytodo_api.js
node --test web/modules/custom/bc_todo/tests/js/*.test.cjs
vendor/bin/phpunit -c web/core/phpunit.xml.dist --group bc_todo
```

PHPUnit requires a configured Drupal test environment (SIMPLETEST_DB;
SIMPLETEST_BASE_URL for the functional test). Run on development only.

Optional browser smoke test with synthetic data (requires Playwright and its Chromium browser):

```bash
node web/modules/custom/bc_todo/tests/js/board-smoke.cjs
```
