# BC Todo SOGo (CalDAV)

Optional Drupal 11 submodule. Synchronizes SOGo **read-only** into an existing
private Faciendo list owned by the current Drupal user **or** a shared list explicitly
assigned to that user through bc_todo_list_assignment. Every imported meeting
gets **priority +2**, the **Møde** tag, the SOGo summary as title, start
date as due date, and location, start/end clock time, and description in
the note. Meeting duration is stored in minutes and rendered as H.MM by
Faciendo, capped at its 6-hour maximum. Meetings over six hours retain an
explanatory note.

Settings: **/todo/sogo**, also linked as **SOGo-kalender** in the menu of
an eligible private or assigned shared list. User enters SOGo username, exact calendar URL,
password, destination list, month horizon (1–12, default 3),
and synchronization interval (15/30/60/120 minutes, default 30).
The "Gem og synkronisér nu" button runs one immediate synchronization.

## Required server prerequisites

- Drupal 11 with the bc_todo module already enabled and schema updates run
  (duration_minutes must exist).
- The Composer-installed sabre/vobject package (already in composer.lock;
  verify presence under vendor/ on the actual server), PHP sodium, DOM,
  XML, and ability to reach sogo.bellcom.dk via verified HTTPS.
- A secure **32-byte** symmetric key, held **outside the webroot and Git**.
  Default file location: /etc/bellcom/bc-todo-sogo.key.
  File contents must be base64-encoded random bytes. It must be readable by
  the PHP-FPM web user and protected from ordinary users. Alternatively set
  the Drupal setting bc_todo_sogo_key_file in the site's LOCAL settings file,
  which must not be committed.
- A functioning Drupal cron. The selected interval is the minimum time
  between syncs; the actual interval is limited by the cron schedule.

Create the key **once only**, before using the settings form. NEVER replace a
key already in use: doing so prevents decryption of previously saved calendar
passwords. Back up the key securely with the database. Do not copy passwords
into Git commits, CLI arguments, or plaintext configuration files.

Run drush en bc_todo_sogo -y, drush updb -y, and drush cr after a
database backup. The submodule creates bc_todo_sogo_map during install.
Existing Faciendo tasks are untouched.

The cron process handles at most three due calendars per invocation and logs
errors without logging calendar passwords or meeting bodies. Settings are
stored per Drupal user in KeyValue with the password encrypted via libsodium.
Imported tasks are tracked by calendar UID/recurrence ID. Repeated syncs update
changed events rather than duplicating them. Missing/removed calendar events
are removed only from the selected authorized destination list and only after a successful
calendar query. An unexpected empty calendar requires two successful scans
before removals. A task deliberately moved out of the selected list is left
alone.

## Notes and limits

- Only HTTPS URLs hosted on sogo.bellcom.dk under
  /SOGo/dav/<user>/Calendar/<calendar>/ are accepted. Redirects are off.
- Reports are capped at 10 MB and 2000 meeting instances, per sync. Past
  week plus selected future months are queried, in the Copenhagen timezone.
- All-day calendar events are ignored (they have no hours).
- Changes made *directly* to synced meeting task title/note/tags/priority may
  be replaced by a later calendar change. Normal nonmeeting tasks are never
  touched.
- A shared list is eligible **only if** its assigned Drupal UID equals the
integration user's UID; being its creator or an administrator is insufficient.
The settings dropdown shows only eligible lists, and the same check runs on
save and before every sync. Revoking the user assignment blocks future syncs.
Switching from a private destination to an assigned shared destination moves
previously tracked meetings to the new list without changing unrelated tasks.
If the old destination is no longer authorized, its tasks are not touched.
The module never writes into SOGo or imports unrelated calendar contacts.
- Deactivating synchronization stops future polling but keeps existing tasks.
  Uninstalling the submodule removes the connection settings and tracking
  table, but retains Faciendo tasks.
- Credentials require a working CalDAV password (possibly an app password,
  depending on SOGo configuration). The shown CalDAV URL alone is not
  sufficient to authenticate.
