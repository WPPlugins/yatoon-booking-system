# Yatoon 4.5.1 release gates

This file separates checks that are reproducible from the package from checks
that require a real WordPress database or third-party credentials. A release
must not turn a planned scenario into a claimed pass.

## Automated package gates

Run `build-tools/release_check_451.py` from the source bundle. It verifies:

- Free and Pro version/header/stable-tag alignment.
- Free/Pro tier constants, Freemius flags, and absence of Pro source in Free.
- No unversioned schema callback attached to `plugins_loaded`.
- PHP syntax, first-party JavaScript parsing, and JSON parsing.
- Every PO catalog has a compiled MO file and a coverage record.
- Production ZIP archive shape and deterministic SHA-256 manifests.

The generated evidence is shipped beside the ZIP files as
`Yatoon-Booking-4.5.1-release-report-zh.md` and
`yatoon-booking-system-4.5.1-manifest.json`.

## Required staging gates

Record site URL, tester, date, WordPress/PHP/MySQL versions, gateway sandbox
account, result, and evidence link for every row.

| Journey | Required variants |
|---|---|
| Upgrade without data loss | 4.2.3 -> 4.5.1, 4.4.5 -> 4.5.1, 4.5.0 -> 4.5.1 |
| Fresh install | Free and Pro, empty DB, network/non-network where supported |
| Booking | Local, Square, Vagaro; single/multi-service; Any Staff; guest |
| Payments | Stripe, Square, PayPal, WooCommerce; success/failure/retry/refund |
| Calendar | Google create/reschedule/cancel; ICS; timezone and DST boundary |
| Messaging | Email, Twilio SMS, WhatsApp template; opt-out and failed delivery |
| Portals | Customer OTP, staff PIN, session expiry, permission boundaries |
| Schema | concurrent first requests, failed ALTER permission, retry, lock expiry |
| Locales | zh_CN, zh_TW, ar, he_IL plus one plural-heavy locale; RTL screenshots |
| Accessibility | keyboard-only flow, focus restoration, screen-reader labels |
| Performance | warm uncached booking request and admin request with query counts |

## Release decision

Production is permitted only when every automated gate passes and all staging
rows above have attached evidence. Provider credentials must never be copied
into this document or a support bundle.

