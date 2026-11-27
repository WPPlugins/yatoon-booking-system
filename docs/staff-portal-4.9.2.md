# Staff Portal maintenance release 4.9.2

This release keeps the existing full-screen layout, lean page, background Square
refresh, history caching, theme colors and optional first-name-only display.

## Corrected behavior

- New staff appointments validate service options and include staff pricing,
  variations and add-ons. Editing only notes, customer details or the booked time
  preserves the confirmed total. Changing the service/staff/options recalculates
  the service price and keeps existing recorded tax/tip amounts and ledger payments.
- A grouped cancellation authorizes and locks every affected appointment before
  changing anything. Local groups commit together. Square cancellations persist
  confirmed results and explicitly report a partial result when another request
  fails. A timeout is checked against Square before the result is decided.
- Staff saves emit the common lifecycle events after commit. A real time change
  resets the reminder schedule; a notes-only edit does not reset sent reminders.
  Square save recovery can finish outstanding lifecycle work on a later retry.
- Today fetches its own date range. Month/week calculations keep calendar dates
  separate from UTC timestamps, including positive UTC offsets. Appointment times
  follow the business timezone.
- Email/SMS login handlers and Google handoff exchange initialize before login.
  Removing the handoff parameter preserves other URL parameters, including plain
  WordPress page permalinks.
- Last visit excludes future, cancelled and no-show appointments. History cache
  invalidation follows booking/client writes, including customer merges.
- Configured and previously rendered builder/block pages are included in staff
  PWA entry-page discovery. Staff display-name changes refresh in active sessions.

## Targeted release checks

On a disposable WordPress installation, check new and edited appointments with
variations, add-ons and employee prices; existing deposits and tips; required and
foreign service options; simultaneous writes to the same slot; ordinary/manager
permissions; repeat and failed group cancellations; and history after a move.

In the browser, check the production minified script, PIN and alternative login,
Today after month navigation, positive and negative UTC offsets, and changing
first-name/full-name settings without signing out. Cover both fresh sessions and
existing data when replacing the previous plugin ZIP.

Third-party test doubles can verify local handling and task queueing. They do not
certify delivery, payments or the merchant's real provider accounts. Before a live
rollout, check the enabled Square/calendar/SMS integrations with the merchant's
sandbox or staging configuration. Back up the existing installation before upgrade.
