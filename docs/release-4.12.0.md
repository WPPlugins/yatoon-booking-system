# 4.12.0 release notes

## Square booking add-ons (Pro)

Off by default (Services > Square modifiers). The recommended setup keeps website add-ons as separate Square services, which Square records and checks out natively; Square modifiers stay on Square's own booking page.

Square catalog sync imports the modifiers attached to bookable Square services as Yatoon add-ons: name, fixed price (or "price varies"), added minutes, single/multiple selection, min/max and on-by-default. Added minutes come from the location's public Square booking page (the Catalog API does not expose them) and are matched to the authenticated catalog by service, list and modifier IDs, location and currency.

- Repeat syncs reuse the same option rows; removed or hidden modifiers become unavailable. Groups with nothing selectable are not shown and never block a booking.
- If the public booking page cannot be read, the add-ons from the last successful sync stay available and the sync log shows a warning. A location or currency mismatch pauses them.
- An add-on whose price or minutes were edited locally is not offered; edit it in Square and sync.
- "Price varies" add-ons count as $0 online, like Square's own booking page; deposits and online payment still work and the final price is settled at the salon.
- Square receives one appointment segment lengthened by the add-on minutes, and the add-on names, prices and minutes in the seller note. Square's API has no documented field to write the selected modifiers themselves, so they do not appear as native modifiers on the Square appointment.

## Appointments with add-ons chosen in Square

Square's Bookings API does not return modifiers chosen on Square's booking page (`modifier_ids` is always empty). A Square-made booking whose service runs longer than its standard length is treated as holding such add-ons: moving it sends only the new start time, so Square keeps them; changing its services, staff or length must be done in Square.

## Other

- Staff app: Google sign-in failures show the reason.
- Fixes: multi-service timezone windows, visit counting, legacy-PIN identification, translated dates and messages.
