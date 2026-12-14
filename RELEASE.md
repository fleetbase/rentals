> v0.1.0 ~ "First release"

---
## Highlights

The first release of Vehicle Rentals: rent out the vehicles you already manage in Fleet-Ops.

- **Today and the availability calendar.** The day's pick-ups, returns and overdue vehicles; every rentable vehicle by day, with drag to create, move and extend, and double bookings refused.
- **Rate plans and the rental fleet.** Hourly, daily, weekly and monthly prices with a distance allowance, excess rate and deposit. Add any Fleet-Ops vehicle to the rental fleet.
- **Rentals from quote to close.** Quote, confirm, check out, check in, extend, cancel and no-show, with rental numbers and an agreement PDF.
- **Check-out and check-in.** Odometer, fuel, checklist, photos, damage and signatures.
- **Charges, deposits and invoices.** Extras, late return, fuel, excess distance, damage, fines and tolls. Closing raises the invoice in Ledger, or a statement of charges without it.
- **Renter records.** Licence and identity details with an expiry check, logged document access, and a retention period after which they are purged.
- **Reminders and emails.** Staff notices for pick-ups, returns, overdue vehicles, deposits to refund and expiring licences; booking confirmations and return reminders to the customer.
- **Analytics.** A dashboard, five reports with CSV export, and custom reports.
- **In Fleet-Ops.** A Rentals tab on vehicles, a Rentals button on customers and contacts, and dashboard widgets.

## Upgrading

New install. Run `php artisan migrate` and `php artisan fleetbase:create-permissions`, and make sure the scheduler runs (`rentals:remind`, `rentals:purge-documents`).
