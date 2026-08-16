# Yatoon 4.5.4 end-to-end acceptance matrix

Run on a staging copy with synthetic customers. Back up first, use provider sandbox/test environments where available, and record the plugin version, runtime profile, WordPress timezone, browser, provider response and Yatoon support reference.

## Required release matrix

| Area | Local lean | Square single-store lean | Expected result |
|---|---:|---:|---|
| Named staff booking | Required | Required | Selected qualified staff remains assigned |
| Any Staff booking | Required | Required | The staff member that exposed the slot is revalidated at confirmation |
| Multi-service visit | Required | Required | Duration, price and staff map remain consistent |
| Guest/group cart | Required | Required | Each attendee remains distinct; partial failure never retries confirmed items |
| Same-slot concurrency | Required | Required | Two simultaneous confirmations produce at most one booking for constrained capacity |
| Cancellation/reschedule | Required | Required | Final conflict check runs and portals show current state |
| No-payment confirmation | Required | Required | One booking, one confirmation, no payment scripts required |
| Deposit/full payment | N/A | Required | One charge and one authoritative ledger state |
| Browser timeout after submit | Required | Required | Outcome-uncertain guidance; no blind retry |
| Duplicate click | Required | Required | Button locks and server safeguards prevent duplicates |
| Delayed webhook | N/A | Required | Booking remains recoverable and later reconciles once |
| Refund | N/A | Required | Provider refund and Yatoon ledger agree |
| No qualified staff | Required | Required | Clear choose-staff/choose-time recovery; customer fields persist |
| Spring-forward DST | Required | Required | Missing wall-clock times are never offered |
| Fall-back DST | Required | Required | Repeated wall-clock time maps to the intended absolute instant |
| Mobile keyboard | Required | Required | Inputs stay visible; bottom controls do not cover fields |
| Long translated labels | Required | Required | No horizontal overflow or clipped totals |

## Browsers and viewports

- Current Chrome desktop and Android Chromium.
- Current Safari desktop and iPhone WebKit.
- 320px narrow phone, 390px common phone, tablet and desktop.
- Keyboard-only navigation, 200% zoom, reduced motion and forced-colors/high-contrast mode.

## Same-slot concurrency procedure

1. Create one disposable service, one qualified staff member and one opening with capacity one.
2. Open two private browser sessions and select the identical absolute start time.
3. Submit both within the same second using synthetic identities.
4. Verify exactly one success; the other must receive a conflict/recovery response.
5. Confirm one local record, one Square booking/payment where applicable and no duplicate notification.
6. Remove the synthetic booking and record the evidence.

## Exit criteria

- No PHP/JavaScript fatal errors.
- No duplicate booking or charge.
- No lost customer form data after a recoverable failure.
- P95 availability under 3 seconds on the test environment; fewer than 1% of production booking/availability requests over 5 seconds after enough samples.
- All release packages pass PHP, JavaScript, gettext, tier-isolation and archive verification.
