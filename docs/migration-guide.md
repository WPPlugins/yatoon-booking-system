# Moving an appointment business to Yatoon

Yatoon includes several migration paths. Choose the one that matches where
your current data lives; make a database backup first and run a preview before
committing any import.

## From another WordPress booking plugin

Open **Yatoon → Import & Migration**. The native table reader detects and can
preview imports from **Bookly, Amelia, and LatePoint**. It reads the source
plugin's local database tables without changing or deleting them. This path
currently imports services, staff, and customers. It does not migrate
appointment history, payments, memberships, or plugin-specific settings.

For another WordPress plugin, export UTF-8 CSV and use **Generic CSV**. This
path accepts services, staff, or customers, up to 20,000 rows and 5 MB per
file. Review the preview report, resolve ambiguous matches, then run the
import. Matching records may be updated; check the report before proceeding.

## From Fresha, Booksy, Vagaro, or another salon platform

Use **Move In From Another System**. Export one CSV per data type, select the
source and data type, upload the file, and review the detected column mapping
and first rows. Missing columns can be mapped manually. Import customers
first, then appointment history and any remaining packages or gift cards.
Imports are limited to 12 MB and 20,000 rows per file. Each completed batch
has an **Undo** action that restores rows it changed and removes rows it added.

This CSV migration is separate from the live Vagaro integration. It brings
exported history and balances into Yatoon; it does not turn on live Vagaro
synchronization. The live integration imports catalog/staff/availability and
creates new Vagaro appointments. It does not currently sync later reschedules
or cancellations or perform scheduled re-imports.

## After importing

1. Keep the source plugin/account available until you have reconciled the
   import and tested new bookings.
2. Review skipped, duplicate, ambiguous, and incomplete rows in the report.
3. Check staff-to-service assignments, business hours, and upcoming openings.
4. Run a test booking and verify its confirmation, calendar, and payment flow.
5. Securely delete downloaded CSV files when they are no longer needed; they
   may contain customer personal information.

Imported historical appointments are kept distinct from live availability.
Service and staff records created only to preserve booking history are
inactive until an administrator deliberately enables them.
