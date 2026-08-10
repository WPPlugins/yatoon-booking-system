# Yatoon 4.4.0 quality assurance

## Automated release gates

- PHP syntax and deterministic business-rule regression tests.
- Static security gates for public appointment management, option ownership, output handling, duplicate repair, and Square update idempotency.
- Chromium desktop/mobile and WebKit mobile booking smoke tests.
- Free/Pro boundary, version, translation, bundle, and ZIP structure checks.

## Disposable WordPress/MySQL test

Install the release candidate in a non-production WordPress site, seed at least one service with two main variations, and run:

`wp eval-file work/tests/integration/wp-e2e-smoke.php`

Test an upgrade from the previous production version as well as a fresh install. Confirm the pre-upgrade snapshot and migration state in Operations > Reliability.

## Square Sandbox matrix

Use a dedicated Sandbox seller and location. Never point automated tests at a live salon account.

1. Create a one-service appointment and verify the local row, Square calendar, staff, duration, and variation.
2. Add one different service variation and verify exactly two active local rows and two Square appointment segments.
3. Repeat the same HTTP submission and verify idempotency prevents another Square mutation.
4. Change only a variation under the same parent service and verify duration, price, and Square variation all change.
5. Simulate a lost update response, re-read Square, and verify the confirmed page instead of a false pending request.
6. Submit from two browsers at the same time; only one request may hold the appointment lock.
7. Exercise closing time, break, Closed Date, staff conflict, and shared-resource conflict cases.
8. Reschedule and cancel; confirm local, webhook, Square calendar, and POS agree.

Environment credentials and destructive cleanup remain deliberately outside the plugin repository.
