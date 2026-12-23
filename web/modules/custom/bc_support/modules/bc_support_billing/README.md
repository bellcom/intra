# BC Support – Fakturering

Drupal 11 submodule of BC Support. Standalone billing storage for each ticket,
separate from the support case lifecycle.

## Workflow

1. Staff select **Fakturering** on a ticket, enter an estimated time, whether
   it is billable, and billable hours.
2. Staff mark billable tickets as **Klar til fakturering**.
3. Users with **close bc support billing** mark them **Faktureret**. The first
   invoicing timestamp is stored. The same permission can reopen a record.
4. Users with **view bc support billing reports** open
   `/support/rapporter/fakturering` from **Rapporter**, filter tickets and
   export an Excel-compatible semicolon-delimited UTF-8 CSV.

Billable hours and estimates are stored in integer minutes. A blank estimate
is represented as NULL; it is not automatically set to zero.
Previously created tickets appear as unclassified and not ready.

The report's date filters are based on **ticket creation date** in
Europe/Copenhagen. The invoicing date is shown separately.
Customer grouping uses the original inbound sender, or the portal creator
for cases that started in Drupal; it is not yet a full organization customer
directory.

## Access

- `edit bc support billing`: estimate, billing choice, hours, mark ready.
- `close bc support billing`: invoicing status, reopen and date.
- `view bc support billing reports`: reporting and CSV.
- `manage bc support cases` is additionally checked for staff UI access.

Initial permissions are granted to existing established support roles by the
module install hook. Review permissions before production deployment.

## Safeguards

No existing case table is altered. Updates are recorded in the existing case
activity log. Concurrent edits are serialized by a per-case lock; the billing
row is merged. An already invoiced case cannot be deleted.

CSV is exported with a UTF-8 BOM, semicolon delimiter and spreadsheet-formula
escaping. It does **not** create an invoice or send data to accounting.

## Test checklist (on a backed-up test database)

- Enable submodule and verify schema and permissions.
- Open an existing ticket without a billing row: all values are empty or
  undecided.
- Register 2,5 estimated hours and 1,75 billable hours.
- Mark ready as staff. Mark invoiced as a billing manager.
- Verify non-manager cannot edit an invoiced ticket.
- Filter reports by customer, case creation date and status; verify totals.
- Export CSV and compare the included tickets to the HTML report.
- Reopen an invoice, verify date reset, and close it again.
- Confirm a closed support case can remain awaiting billing.
- Confirm invoiced tickets cannot be permanently deleted.
