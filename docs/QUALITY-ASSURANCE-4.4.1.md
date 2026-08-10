# Yatoon 4.4.1 release checklist

## Automated gates

- PHP syntax validation for non-vendor PHP files.
- JavaScript syntax validation for readable production sources.
- Domain, security, performance, category, booking-flow, and manage-services regressions.
- Block API/version metadata, translation catalogs, package-tier separation, and production-bundle checks.
- WordPress Plugin Check review for the Free package.

## Appointment safety

- Create, change, reschedule, and cancel single- and multi-service appointments.
- Confirm closing hours, breaks, Closed Dates, qualified staff, existing bookings, and shared resources are enforced.
- Confirm Any staff only assigns a qualified and available staff member.
- Confirm the final pre-save check rejects simultaneous conflicts without partially changing the appointment.

## Square and recovery

- Confirm new and changed appointments appear in Square Calendar and POS.
- Confirm sync and webhook status appear in Operations and stale checks show Needs attention.
- Exercise a failed background job, retry it, and export privacy-safe diagnostics.
- Create an upgrade snapshot and verify the restore control on staging.

## Browser and presentation

- Test current Chromium desktop, Chromium mobile, and iPhone Safari/WebKit.
- Test category overflow, dialogs, keyboard focus, reduced motion, long labels, and narrow admin screens.
- Purge caches and repeat a complete booking after changing the theme or optimization plugin.
