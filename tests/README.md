# Focused 4.8.0 integration regressions

This runner uses real WordPress APIs and a real MySQL/MariaDB database. It is
not a mock-only test and does not require PHPUnit. It exercises the plugin's
existing PWA, identity, review-eligibility, cron-label, and advisory-lock code.

Use an **empty disposable site** with WP-CLI, Yatoon activated, and an
administrator named `qa_admin`. Disable outbound mail, provider HTTP calls,
and automatic cron execution on the test site. No provider keys are needed.

From that WordPress site's root:

```sh
YATOON_QA_DISPOSABLE=1 wp eval-file wp-content/plugins/yatoon-booking-system/tests/release-regressions.php
```

The runner refuses to proceed if the bookings table is not empty. It inserts
temporary appointment rows, restores touched options/preferences, and deletes
its fixtures in a `finally` block. Never run it against a real business site.
It cannot be run through an HTTP request and is not loaded by the plugin.

The 31 assertions cover:

- Default 192/512 PNG dimensions and refreshed URLs, an uploaded business logo,
  image MIME type, and invalid-logo fallback.
- Google/Apple/Facebook sign-in remaining disabled by default.
- Removal of the duplicate global review prompt; Today-only visibility and
  permission checks; site age; distinct completed appointment units; exclusion
  of cancelled-only and partially unfinished visits; legacy and current
  permanent opt-outs and snoozes.
- Cron scheduling intervals remaining available without translation calls
  before `init`, and translated display labels after `init`.
- Advisory locks preventing another physical database connection from taking
  an already-held calendar lock, and allowing acquisition after release.

For environment details, results, and limitations, see `docs/validation.md`.
