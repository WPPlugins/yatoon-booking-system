# AJAX security audit — 4.5.5

The release preflight scans AJAX registrations across every first-party PHP file, rather than only `class-yatoon-ajax.php`. In the Free 4.5.5 package it inventories 185 literal registrations (137 unique actions, including 46 public registrations) and two dynamic registration sites.

| Handler class | Required protection |
| --- | --- |
| Public booking, availability, contact, waitlist, OTP, and upload handlers | WordPress AJAX nonce; server-side validation and request throttling remain handler-specific |
| Administrator-only read/write handlers | WordPress AJAX nonce plus an explicit capability check |
| Google Calendar OAuth callback | `manage_options` plus a short-lived, single-use OAuth state checked with `hash_equals()` |

The Google OAuth callback intentionally does not use the normal admin AJAX nonce because the browser returns from Google with an OAuth state value. All other registered handlers are required to verify a WordPress nonce. Publicly callable handlers are paired with `wp_ajax_nopriv_*`; their logged-in aliases intentionally use the same nonce and validation path rather than requiring administrator capability.

The executable contract is `build-tools/release-preflight.ps1`. It rejects a public action without an authenticated twin, a public-action file without nonce/state and auth/rate/token primitives, unsafe release artifacts, and any disagreement among the plugin header, runtime/database constants, and readme stable tag. Dynamic sites remain reported separately so their generated action lists receive explicit review.
