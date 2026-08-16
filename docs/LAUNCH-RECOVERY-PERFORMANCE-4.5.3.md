# 4.5.3 Launch, Recovery, and Performance Guide

## Five-minute launch

1. Open **Yatoon > Setup Wizard** and enter the business name, email, hours, and booking-page choice.
2. Add or import at least one active service and one active, bookable staff member.
3. Square stores: connect the Square account and select the correct Square location. Never paste credentials into a support ticket.
4. Open the generated booking page and complete one test appointment from service selection through confirmation.
5. Confirm that the appointment appears in both Yatoon and Square, and that the customer and business notifications arrive.

Do not publish the booking link until all items on the final launch checklist are green.

## Booking recovery center

Open **Yatoon > Operations > Reliability**. The recovery center separates four failure areas:

- **Payments:** review bookings stuck in pending, processing, or failed for more than 15 minutes. Verify the payment in Square before changing the booking status; never charge again merely because the browser timed out.
- **Calendar and Square sync:** run **Sync Square now**, inspect the latest webhook and sync health, then retry failed jobs only after connectivity is healthy.
- **Notifications:** run due reminders, inspect failed email/SMS jobs, and verify sender credentials. A booking remains valid even if a notification fails.
- **Database and upgrades:** create a snapshot before repair, confirm the schema version, and export diagnostics before restoring anything.

The diagnostics export excludes API secrets and customer rows. Attach it to support requests before changing credentials.

## Performance baseline

Open **Yatoon > Performance** and click **Run baseline** after enabling the intended runtime profile. Run it three times with the same plugins, theme, cache state, and logged-in account. Record the median browser time and compare like-for-like results.

The baseline records:

- runtime profile;
- server execution time;
- browser round-trip time;
- database-query delta;
- PHP peak memory;
- shipped booking CSS and JavaScript bytes;
- only aggregate counts of services, staff, and active bookings.

It is read-only, performs no payment or remote Square operation, and stores no customer details. Production request timings continue to show actual availability and booking AJAX behavior for the last 30 days.

## Release acceptance

Before publishing an update, test desktop and mobile flows for:

- service names and translated labels that wrap to two or three lines;
- a narrow summary sidebar and a cart with multiple services;
- opening the mobile keyboard for every customer field;
- expired slots, payment timeouts, offline/network errors, duplicate clicks, and retry messages;
- create, reschedule, cancel, deposit/payment, refund, webhook, reminder, and Square reconciliation;
- upgrade from a production backup and rollback from the generated snapshot.

Real payment, delivery, and synchronization results must come from staging or the operating store; they must never be inferred from a static code test.

