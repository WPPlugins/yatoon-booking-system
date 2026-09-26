# Release regression gate

Run this checklist on both Free and Pro ZIPs before approving a release. Use a
disposable WordPress site with a database snapshot, mail capture, and payment
provider sandbox credentials. Record the ZIP checksum, WordPress version, PHP
version, package tier, and pass/fail result for each run.

## Automated checks

- Run the PHPUnit tests in `tests/` with the WordPress plugin test harness.
- Run PHP syntax validation on every shipped PHP file, including both
  unminified and generated files.
- Install and activate each ZIP independently. Confirm that the Free package
  does not load Pro-only integrations and that Pro without a license still
  supports local bookings.
- Run at minimum on WordPress 5.8 / PHP 7.4 and the current WordPress release /
  PHP 8.4. Add the site's supported MySQL and MariaDB versions to the run log.

## Upgrade and migration checks

1. Upgrade an existing site with representative data from the previous stable
   build. Verify booking/customer counts, custom settings, staff capabilities,
   and old booking links before and after migration.
2. Repeat with a deliberately partial schema (one migration column/table
   missing), and confirm the site reports/retries the migration without
   advancing the schema marker prematurely.
3. Run a direct Bookly, Amelia, and LatePoint import preview where source
   tables are available. Confirm preview is read-only, duplicate/ambiguous
   rows are reported, and an import does not alter the source plugin tables.
4. Run CSV customer, booking, package, and gift-card imports. Confirm preview,
   manual column mapping, duplicate handling, undo of created and updated
   rows, and retry after an expired preview.
5. Run the Free staff-limit import case and verify excess imported staff remain
   inactive rather than being deleted or made bookable.

## Booking, concurrency, and payment checks

- When phone is optional, submit with name and email but no phone and confirm it succeeds; when phone is required, confirm the field is marked required and omission is rejected.
- Submit the same booking twice rapidly and from two browser sessions. Only
  one should occupy the slot; the other should receive a useful conflict.
- Race a reschedule against a second booking for the same staff/resource.
  Confirm the final server-side check prevents overlap and releases locks on
  every error path.
- Test start/end-of-day, overnight/long services, location time zones, and
  both daylight-saving transitions in a zone that observes DST.
- In each payment sandbox, complete a payment while forcing the booking write
  to fail. Verify no successful charge is silently orphaned and the customer
  receives a recovery path. Retry payment callbacks and refunds to verify
  idempotency and ledger totals.
- Replay an identical signed webhook delivery and return timeout/5xx once.
  Verify retries reuse the delivery ID and do not duplicate downstream work.
- Test Square OAuth connect, token refresh, disconnect, revoked token,
  temporary API failure, and Local-mode fallback. Confirm Vagaro behavior is
  labeled as catalog import plus booking creation only.

## REST data and permission checks

- Create a key with only `bookings_read`; GET works, while booking writes,
  refunds, unknown Yatoon routes, and non-Yatoon routes are rejected.
- Confirm new keys default to `automation` only; booking write, customer data,
  refunds, and `sensitive_data` remain unchecked until explicitly selected.
- Create a key with an expiry and verify it works before the expiry and returns
  401 after it. Revoke another key and verify immediate rejection.
- Verify booking and customer responses omit personal data, notes, consent,
  design references, and payment identifiers by default. `include_sensitive=1`
  must fail without the dedicated permission and must succeed only when both
  the selected key scope and user's WordPress capability allow it.
- Send booking and customer write requests with unauthorized
  `include_sensitive=1`. Confirm they return 403 before creating or changing
  any record, so a rejected response cannot conceal a successful write.
- Confirm the old key format still works for its existing route permissions,
  but cannot retrieve sensitive fields after the safer response default.
- Verify a migrated legacy key remains usable during its 90-day rotation
  window, appears as a legacy key in Settings, then returns 401 after expiry.
- Confirm API keys over plain HTTP remain rejected and are never accepted by
  `wp/v2` or wp-admin routes.

## First-booking and support checks

- On a clean Free install and a clean Pro install, reach a successful test
  booking without configuring payments, Square, Vagaro, AI, or automation.
- Verify the setup links to Import & Migration, the booking page is created,
  and the test booking appears in the calendar and customer record.
- Verify disconnected/expired provider states show the next action and that
  Local mode remains available when external providers are unavailable.
- Re-run the migration guide examples and support diagnostics; ensure exported
  support data contains no credentials, API keys, or customer PII.

Do not approve the ZIP when any data-loss, double-booking, double-charge,
permission-boundary, or migration-rollback check fails. Attach logs with
secrets and customer details removed.
