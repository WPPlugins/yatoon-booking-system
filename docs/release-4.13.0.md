# 4.13.0 release notes

## Walk-ins and turns

Appointments > Walk-ins & turns. Staff clock in when they arrive; that sets the turn order. Walk-ins are added to a waiting list with their services, and Yatoon suggests the next person: free now, able to do the services, no booked appointment in the way, and the fewest turns today (ties go to whoever has waited longest since their last turn). Each waiting customer is pointed at a different person. Half-turn services, whether requested customers and booked appointments count as turns, and the default length are set under Turn rules. While a walk-in is in service, that person is blocked for online booking (through the external busy-time filter, so it applies in every booking mode). Walk-ins are not appointments and are not sent to Square or Vagaro.

## My earnings (staff app)

More > My earnings shows the signed-in employee their own appointments for today, this week, last week, this month or last month: service sales, tips recorded at checkout or paid online, and commission where compensation rules are in use (Pro). Commission is counted once an appointment is marked completed. The owner can turn this off, or hide commission, under Staff > Staff app settings.

## Dashboard language

Each team member chooses their own dashboard language in setup step 1 or from the top bar (More). It is saved as their WordPress profile language, so the website and customer messages keep the site language. Where the server allows it, the matching WordPress language pack is downloaded too.

## Daily close

Reports & insights > Daily close (also in the front desk menu). For the chosen day it counts money as it was recorded: payments by method (cash, card, online by provider, other) after refunds, with gift card and prepaid balance tenders listed apart because that money was counted when the balance was sold; prepaid balances sold or refunded that day by method, with the bonus given; tips and appointment sales per team member, plus walk-ins served; and visits from that day that still owe money. The cash drawer takes the opening float and cash paid out, adds cash payments and prepaid sales taken in cash, and compares the expected cash with the amount counted. Saving keeps the close (one per day, updated if saved again) with a snapshot, and the screen warns when payments change after a day was closed. Only money recorded in Yatoon is counted; payments taken on a Square or Vagaro terminal stay in that system's own report. Payments use the WordPress time, bookings the salon time and the gift card ledger the database clock; each is read with its own day boundaries. The page prints cleanly.

Also fixed: manual refunds recorded under Orders were saved but not counted, so the order's paid amount and status did not change.

## Attendance

Reports & insights > Attendance. Team members clock in and out on Walk-ins & turns (front desk) or in the staff app under More > Time clock, after signing in with their PIN; the staff app option can be turned off on the Attendance page. Clocking in from either place also puts the person on today's turn list, and clocking out takes them off. The page shows hours per team member for this week, last week, this month, last month or chosen dates, and every clock-in record with where it came from. A clock-in left open for more than 16 hours counts as a missing clock-out and is not counted until a manager adds the time. Managers can add, change or delete records; a changed record keeps the first recorded times and who changed it. Export CSV gives hours (h:mm and decimal) for payroll. Requires the Manage staff permission.

## Passkeys

Customers sign in to My Appointments once with a code, Google or Apple, then add a passkey from the prompt after sign-in or from Profile. Next time they tap Sign in with a passkey and confirm with Face ID, Touch ID, Windows Hello or the phone's screen lock; on a computer, the browser can also show a QR code to use the passkey on their phone. The passkey is tied to the email or phone the customer proved, and only its public key is stored on the site (kept out of settings backups and removed when the client's personal data is erased). Passkeys need HTTPS and can be turned off under Settings > Customer Portal > Login Page Text.
