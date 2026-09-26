=== Yatoon Salon Booking & Appointments ===
Contributors: yatoon, freemius
Tags: booking, appointments, salon, spa, beauty
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 4.7.7
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Create your first local appointment in about 5 minutes—no Square account or complex setup required.

== Description ==

**From activation to your first test booking in about 5 minutes.**

Choose a service template, add one staff member, confirm hours, and Yatoon creates the booking page for you. Preview it, run a test booking, then copy the link or generate a QR code—without connecting Square, payments, AI, or other advanced tools.

Yatoon gives salons a polished booking experience for clients and a practical local booking toolkit for the team. Clients choose services, add-ons, professionals, dates, and times on mobile; staff manage the day from WordPress.

**[Try the live booking demo](https://yatoon.com/bookingdemo/)** - no account or installation required.

**Watch the complete mobile booking demo:**

https://www.youtube.com/watch?v=QFeTBgVERaE

Built for nail salons, hair salons, barbershops, spas, beauty studios, and other appointment-based businesses. Yatoon has also been used for daily bookings at a real nail salon for more than a year.

**Local-first workflow:** Free keeps scheduling, availability, customer records, and bookings inside WordPress. External payment, calendar, messaging, and platform connections are Pro features.

= What Free includes =

* Local WordPress scheduling, availability checks, customer records, notifications, and booking management
* Mobile booking for services, options, professionals, dates, times, customer details, and confirmation
* Customer self-service for reviewing, rescheduling, cancelling, and rebooking appointments
* Staff calendar workflows with mobile rescheduling, temporary breaks, shared-resource checks, and capability-based Yatoon roles
* Services, categories, images, variations, add-ons, pricing, staff qualifications, schedules, breaks, and closed dates
* Waitlist, service menu, customer portal, staff portal, booking blocks, Elementor, and shortcode integrations
* Customer-facing AI Chat when WordPress AI Client and a provider are connected and Chat is enabled by an administrator

Third-party integrations are optional and require their own accounts, credentials, supported regions, and provider terms. Local mode continues to work inside WordPress when an external provider is unavailable.

= What customers experience =

* A mobile booking flow for services, variations, add-ons, professionals, date, time, customer details, and confirmation
* Several services or guests in one booking journey, with separate staff choices and reference photos where enabled
* Clear service durations, prices, appointment summaries, directions, and calendar actions
* Secure self-service for viewing, rescheduling, cancelling, rebooking, and eligible service changes
* A branded service menu, discovery storefront, portfolio, favorites, quick rebooking, and lightweight installable customer app

= What your team manages =

* Services, categories, images, variations, add-ons, pricing, staff qualifications, and schedules
* Business hours, staff schedules, breaks, time off, closed dates, and availability rules
* Appointment calendar, client records, notes, reports, notifications, and waitlist
* Mobile-friendly rescheduling, temporary break controls, shared-resource checks, and role-specific staff workspaces

Before a booking or sensitive change is saved, Yatoon rechecks staff qualification, schedules, breaks, closed dates, existing appointments, shared resources, and relevant external availability. If a time is taken during checkout, the customer keeps their details and gets a clear recovery path.

= Add it to any WordPress page =

Use the native block, Elementor widget, or one of these shortcodes:

* `[yatoon_booking]` - complete booking form
* `[yatoon_service_menu]` - visual service menu with Book buttons
* `[yatoon_customer_portal]` - customer self-service portal
* `[yatoon_staff_portal]` - mobile staff schedule portal
* `[yatoon_discovery]` - discovery storefront and booking entry points

== Installation ==

1. Install and activate **Yatoon Salon Booking & Appointments**.
2. Open **Yatoon Booking > Launch Center** and start the 3-minute local setup.
3. Pick a service template, add your first staff member, and confirm availability.
4. Preview the automatically created booking page and complete one test booking.
5. Copy the booking link or generate its QR code. Add optional payments, calendars, AI, and growth tools later.

== Screenshots ==

1. Mobile booking flow: services, add-ons, staff, date, time, and a clear appointment summary.
2. Service menu with categories, images, durations, prices, and Book buttons.
3. Staff selection with Any Staff, preferred professional, and real available openings.
4. Multi-service and group booking for several services or guests in one visit.
5. Confirmation receipt with services, times, prices, directions, and calendar actions.
6. Customer self-service for reviewing, rescheduling, cancelling, and rebooking.
7. Mobile Staff Portal with a practical day schedule.
8. Admin calendar, service catalog, customer records, and appointment management.
9. Booking confirmation with services, times, prices, directions, and calendar actions.
10. Customer self-service and mobile staff booking screens.

== Frequently Asked Questions ==

= What does Pro add? =

Pro adds unlimited staff, two-way Square Appointments synchronization, one-way Vagaro import with booking creation, online payments and deposits, no-show tracking, SMS and calendar integrations, advanced customer self-service, growth tools, multi-location operations, and priority support.

= Does Yatoon require Square? =

No. Yatoon Free runs in Local mode inside WordPress. Square, Vagaro, Stripe, PayPal, Twilio, Google Calendar, and Outlook Calendar are optional integrations.

= How does AI Chat connect, and how fast is it? =

AI Chat uses the WordPress AI Client and the provider connections configured by the site owner. It does not use a separate AI Relay or expose provider credentials in the browser. The chat keeps the complete provider response and shows a clear sending state; it does not use fake character-by-character playback. The current public WordPress AI Client returns a complete text result rather than exposing a stable token-stream API to plugins, so this release does not claim token-by-token streaming.

= Are AI features enabled automatically? =

No. New installations keep Chat Concierge, the booking-form Style Assistant, natural-language rescheduling, and reply drafts off until an administrator enables each feature. Connecting a provider or entering an API key does not publish an AI widget by itself. Existing sites keep their saved settings when updating.

= What does the Square integration cover? =

Yatoon Pro supports two-way Square Appointments synchronization - creating, updating, and cancelling Square bookings and receiving Square webhooks - plus Square online payment, deposit, and refund options. Point of sale is limited to recording that an appointment was paid in Square POS or Tap to Pay so it settles correctly in Yatoon's own reports and invoices; Yatoon does not replace the Square point-of-sale application.

= What exactly does the Vagaro integration do? =

It reads services, staff, and availability from Vagaro and creates new appointments in Vagaro when a customer books. It is an import plus booking creation, not two-way synchronization: Yatoon does not push Vagaro reschedules or cancellations, receive Vagaro webhooks, or run a scheduled re-pull.

= Can customers book more than one service or guest? =

Yes. Each guest can have separate services, staff assignments, timing, and reference photos while remaining part of one booking journey.

= Does Pro support deposits and online payments? =

Yes. Configure the provider and deposit rules required by your business, then test the complete payment and refund workflow in the provider's test environment before going live.

= Does the no-show rule charge the customer automatically? =

It requires a deposit; it does not take money on its own. Once a customer reaches your threshold, their next booking is treated as a deposit booking and checkout asks for the deposit amount configured under Payments, through the gateway configured there. If no deposit gateway is set up, the rule can only flag the customer.

= How does Yatoon protect against schedule conflicts? =

It checks staff qualification, working hours, breaks, closed dates, existing appointments, shared resources, and external availability where applicable. A final server-side check runs immediately before the change is saved.

= Can customers and staff manage appointments from a phone? =

Yes. Customers can use the lightweight booking app and Customer Portal, while the Staff Portal is designed for mobile daily operations.

= Does Yatoon work with page builders? =

Yes. Major booking surfaces are available through Gutenberg blocks, Elementor widgets, shortcodes, and adapters for Bricks, Beaver Builder, Divi, and Brizy.

= Is Yatoon multilingual? =

Yes. Yatoon is translation-ready and includes maintained catalogs for Simplified Chinese, Traditional Chinese, Spanish (Spain and Mexico), and Vietnamese. English is the source language, and site owners can edit their own service names, descriptions, policies, and labels.

= Can I move from another booking plugin? =

Yes. Import & Migration can read services, staff, and customers from Bookly, Amelia, and LatePoint on the same WordPress site, or import services, staff, and customers from CSV. The migration guide describes preview, conflict review, and what is not transferred.

= Where can I get help? =

Downloads, licensing, updates, and priority support are available through [Yatoon.com](https://yatoon.com/). Copy the privacy-safe technical summary from Operations when reporting an integration problem.

== External Services and Privacy ==

**Google Maps - `www.google.com/maps`.** The confirmation page displays a lazy-loaded map when a business address is configured. The preview sends the public business address and normal browser connection information to Google; it does not include customer names, email, appointment details, or manage tokens. Clicking the map opens Google Maps directions to that address. See [Google Privacy](https://policies.google.com/privacy) and [Google Terms](https://policies.google.com/terms).

Free Local mode performs booking and availability inside WordPress and does not require Square, Vagaro, Stripe, PayPal, Twilio, Google Calendar, Microsoft Outlook, or Meta WhatsApp.

Every external service Yatoon can contact is listed below with what is sent, when it is sent, and the provider's own policies. Nothing in this list is contacted unless the corresponding feature is switched on by an administrator.

**Fonts.** Yatoon does not download fonts from any remote host, and does not bundle font files either. Choosing a font family under Brand & Colors only adds that family name to the CSS font stack; otherwise the system font is used.

**Yatoon push relay (Cloudflare Worker) - `https://yatoon-api.yatoon.workers.dev`.** Optional and disabled by default. When explicitly enabled, Yatoon sends a signed, pseudonymous browser push subscription endpoint and a generic event type to this Cloudflare Worker. Customer names, contact details, services, appointment times, and notes are never sent. See [Yatoon](https://yatoon.com/) and the [Cloudflare Privacy Policy](https://www.cloudflare.com/privacypolicy/).

**Freemius - `https://api.freemius.com`.** Used for optional account connection, licensing, plugin updates, and upgrade screens. It is contacted only when an administrator opts in or uses one of those features. See [Freemius Privacy Policy](https://freemius.com/privacy/) and [Freemius Terms](https://freemius.com/terms/).

**Provider integrations.** Each service below is contacted only when an administrator has configured its credentials and switched the corresponding feature on, and only while performing the action that needs it. Provider credentials are stored encrypted in WordPress; Yatoon diagnostics must not include them.

**Free package providers.** Free can use the following optional services when the site owner enables them:

* Google Maps - `www.google.com/maps` (confirmation-page directions map)
* OpenAI - `api.openai.com` (optional AI assistant)
* Anthropic - `api.anthropic.com` (optional AI assistant)
* Google Gemini - `generativelanguage.googleapis.com` (optional AI assistant)
* Cloudflare Turnstile - `challenges.cloudflare.com` (optional booking-form bot check)

Before any customer text can reach an AI provider, an administrator must enable the relevant AI feature, and Yatoon requires explicit one-time customer consent and screens the message for sensitive data. Customer-facing AI is off by default on new installations, and connecting a provider alone does not publish it.

Site owners are responsible for obtaining required consent, publishing an accurate privacy notice, configuring retention, and complying with the rules of their region and chosen providers.

== Changelog ==

= 4.7.7 =
* Reorganized Settings around Booking Theme and Apps & PWA, and expanded keyword search across settings.
* PWA icons now use the business logo, with WordPress Site Icon and Yatoon fallback options.
* Added translations for new settings and migration guidance in all seven maintained language catalogs.
* Added regression tests and a release gate for upgrades, migration, concurrency, payments, webhooks, time zones, and API permissions.
* Added a migration guide and linked existing migration paths from quick setup.
* Sensitive customer, note, consent, design, and payment-reference fields are omitted from REST booking/customer responses unless explicitly requested by an authorized caller.

* Added starter service templates, CSV import for services and staff, and one-click booking-link, QR, Facebook, WhatsApp, and X sharing tools.
* Added a first-booking celebration and kept advanced AI, membership, loyalty, inventory, automation, and operations screens out of the initial setup path.
* Added clearer deactivation feedback focused on setup friction, failed test bookings, missing features, and competing plugins.
* Pro adds Square OAuth with encrypted credentials, automatic token refresh, local disconnect controls, instructions for revoking access in Square, and a safe local fallback for definite pre-booking authentication failures.

= 4.7.6 =
* Signing out of the Staff Portal now ends the session on the server, not just in the browser. Previously the sign-out button only cleared local data, leaving the staff token usable until it expired on its own; if the sign-out request fails the portal now stays signed in and says so rather than implying it worked.
* Fixed the installable offline app never registering: the Service Worker scripts are served through a rewrite rule, so WordPress redirected them to a trailing slash and the browser refused them. Both the booking and staff workers now load, and the error they logged on every page is gone.
* The calendar's booking popover now re-checks which way it should open while the day grid scrolls, instead of keeping the direction it was given when it opened.
* Stopped shipping three Pro-only admin screens that no Free site could reach.
* Added a guided first-run flow for Business, Team, Services, real staff availability, and the Booking Page, with a dashboard checklist for anything skipped.
* Fixed Review Request emails so `{service_name}` is populated from the linked service, added a real-booking preview, and replaced the overly promotional Google CTA with a calm invitation to share honest feedback.
* Removed stray asterisks from review settings and email buttons, and stopped filtering Google review invitations by an internal rating so every invited client receives the same optional feedback path.
* Made internal star-rating emails opt-in, prevented them from being sent alongside the direct Google review request, fixed their settings save path, and added their service details and delivery outcomes.
* Replaced the short in-memory delivery history with an additive database-backed delivery ledger, migrating retained records and adding Sent / Failed filters plus 25 / 50 / 100 row pagination.
* Added scoped color modes: Customer Booking Widget supports Follow system, Light, and Dark; Yatoon Admin and Staff Portal support Light and Dark.
* Added a shared semantic color-scheme token layer without duplicating the existing Beauty, Clean, and Luxury theme styles.
* Updated the booking progress Current state to use each selected theme's primary, border, and Light/Dark/Follow-system surface tokens instead of a fixed fill; completed steps remain green.
* Fixed Theme Preview persistence so Save Theme always saves the theme currently being previewed and the matching seasonal effect.
* Restored Custom as an explicit storefront choice: named themes now control their complete component palette, while Custom applies the merchant's saved colors and per-button styling without deleting those settings.
* Added the Custom Theme Library: Brand & Colors edits become a pending Custom theme, then can be named, saved, applied, renamed, or deleted. Free stores one Custom theme; Pro stores up to five.
* Made Custom Theme Library management discoverable beside Brand & Colors: saved themes now have explicit Use, Edit, Rename, and Delete actions, and a visible pending-save prompt appears after palette changes are saved.
* Loaded the Custom Theme Library controller on the Brand & Colors menu itself, so its top-of-page prompt and save, use, edit, rename, and delete actions work on the screen where palette changes are made.
* Moved the Custom Theme Library into the actual Brand & Button Settings screen, made Brand saves mark a pending Custom theme through its Settings API path, and made that screen available in Free with the one-theme limit.
* Added saved Custom themes by name to Front-end style and Theme Preview. Choosing one applies its complete saved snapshot; later visual edits clear the active snapshot and require an explicit update or new saved theme.
* Fixed named Custom themes sharing the last globally saved palette. Save or Update now captures the current Brand controls as an independent sanitized snapshot, so every saved theme restores its own appearance.
* Clarified the Custom Theme Library workflow: Edit this theme loads its saved controls, Apply theme activates a saved theme, and Save changes to selected theme stores edits explicitly.
* Removed the redundant Custom-theme selector. Editing a named theme now locks that exact theme as the save target, loads its stored controls immediately, and sends the live form snapshot as JSON so saved themes cannot be confused with one another.
* Simplified Custom Theme Library actions to one Use and edit this theme control, which activates the selected theme, loads its values, and locks it as the only save target.
* Seasonal effect controls now appear only for their matching theme: Festive Red Snowfall, Halloween Bats and Pumpkins, or Emerald Sparkles. Restored the optional Halloween pumpkins and gave all seasonal effects gentle free-direction drift and rotation while preserving reduced-motion support.
* Added the Modern booking theme with structured cards, contemporary spacing, teal actions, refined focus states, and full Light/Dark compatibility.
* Added a scoped Theme Preview to Booking Experience settings with Beauty, Clean, Luxury, and Modern specimens, plus a nearby Save Theme action that persists the selected theme and its matching seasonal effect; Preview controls only expose Snowfall for Festive Red and Bats for Halloween.
* Added the Festive Red booking theme with Light/Dark/Follow system support and an optional low-density, reduced-motion-safe Seasonal Snowfall effect scoped to the booking widget and Theme Preview.
* Organized Core and Seasonal themes in settings and added the polished Halloween theme with optional reduced-motion-safe bat decoration in the widget and Theme Preview.
* Improved Festive Red Snowfall contrast and stacking so the optional effect remains visible above widget surfaces without intercepting interaction.
* Kept booking data, APIs, and permissions compatible; the only new database object is the additive notification delivery ledger.

= 4.7.5 =
* Added a Delivery activity view with Sent / Failed filters across the retained WordPress email outcomes, explicit retry feedback, and a notification-only retry action that avoids racing an in-progress worker.
* Improved Front Desk performance for busy days with server-backed customer, service, status, and professional filters that remain compatible with incremental Load more results.
* Added import conflict reporting for duplicate, ambiguous, and incomplete rows, with preview-safe results and bounded sample details before records are changed.
* Added deeper salon reporting metrics including repeat-client, retention, rebooking, cancellation, no-show, completion, average-ticket, booked-hour, commission, contribution, and forward-revenue views.
* Made multi-location and shared-resource scheduling consistent across calendar, Front Desk, availability, booking, and customer workflows.
* Added location-aware waitlist storage, filtering, exports, claim links, and scheduled availability checks. The waitlist migration is represented by schema manifest revision 16; the internal YATOON_DB_VERSION remains 4.7.1.
* Updated release metadata and Dashboard generated assets for 4.7.5.

= 4.7.4 =
* Added a Daily Staff Time Grid with one shared local-time axis across employee columns, precise appointment placement and duration, overlap lanes, break and unavailable backgrounds, shared-resource visibility, and a current-time line. Desktop moves continue through existing availability and server-side reschedule validation; mobile keeps a single-employee grid with Move / Reschedule fallback.
* Made appointment cards quicker to inspect: hover-capable desktop pointers show the existing quick preview with a short handoff delay, while desktop clicks, touch taps, and keyboard activation open the existing full appointment details modal. Move / Reschedule remains in the card action menu, and calendar source, minified, RTL, and manifest assets were rebuilt.
= 4.7.3 =
* Restored the customer-facing AI Chat as a shared Free and Pro feature. Both packages now load one canonical Concierge class and six shared traits; customer chat remains available in Free when an administrator connects a provider and enables it.
* Kept customers inside AI Concierge when final contact validation rejects a phone number, email address, or customer name. The editable contact form now reopens with the entered details preserved.
* Fixed typed chat messages being accepted before the AI consent box was checked. The consent gate now covers every typed message before it is added to the conversation.
* Improved multi-person chat booking so shared services, guest names, selected options, prices, durations, and professionals remain correct through review and confirmation.
* Improved the mobile chat control, service and option selection, running visit summary, and recovery when a customer changes a service, professional, date, or time.
* Added clearer local booking workflows for mobile staff rescheduling, temporary breaks, shared-resource checks, and capability-based Yatoon roles.
* Completed the 4.7.3 release metadata and asset-manifest updates, and removed obsolete Concierge build artifacts from both release packages.

= 4.7.2 =
* Added the customer-facing AI Chat to Free and Pro as an opt-in feature. Customers can describe what they want, review real services and availability, and continue through the existing booking flow.
* Hardened AI chat input, consent handling, sensitive-data screening, bounded requests, multilingual responses, and provider rate limits.
* Improved customer self-service, responsive booking layouts, availability checks, notifications, and local booking reliability.
