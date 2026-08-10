# Real Salon Case Study and Launch Guide

Yatoon Booking System is developed against an operating nail salon workflow and has been used in that real store for more than one year. That evidence supports workflow maturity, not a universal performance claim: each merchant must measure its own booking conversion, no-show rate and staff adoption.

## What the live-store use validates

- Customers can complete single-person and group bookings on a real service catalog.
- Staff can run daily arrival, service completion and checkout actions from the staff portal.
- The team has repeatedly refined the product from actual front-desk and customer feedback.
- Local mode and the public booking form are not showcase-only prototypes.

No customer names, private appointment records or invented conversion figures should be used in marketing. Publish screenshots only after removing personal data and obtaining the store owner's approval.

## Recommended setup

1. Add services with a clear customer-facing name, realistic duration and price.
2. Upload a consistent square or landscape image for each important service. Yatoon supplies a branded fallback when an image is missing.
3. Keep one primary brand color and use green only for success/confirmation states.
4. Configure `Any Staff` unless a service genuinely requires a specific technician.
5. Test confirmation email, reminders, cancellation and rescheduling with a real test customer.
6. Publish Customer Portal and Staff Portal pages, then add them to the appropriate site navigation.

## Booking page quality check

- Service and option names remain readable on a 390px-wide phone.
- Single appointment reaches date/time without extra guest controls.
- Group appointment returns to **Add guests and services** after adding another service for the same person.
- Adding, editing, reordering or removing a service clears an obsolete selected time.
- Missing service images show the branded placeholder, never a gray empty block.
- Staff, date and time edit controls appear only when they have a valid selection.
- Keyboard focus is visible and all icon-only actions have an accessible label.

## Operational workflow

Staff should start in **Today**, use Check-in when a guest arrives, Complete when service work ends, and Checkout to record payment. Managers can use Reports, Waitlist and Customer records for daily follow-up without changing the public booking flow.

## Performance

Use appropriately sized WebP/JPEG service images, keep page-builder animation around the booking shortcode minimal, and clear page/CDN caches after changing brand settings or updating the plugin.
