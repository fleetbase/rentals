<p align="center">
    <img src="assets/icon.png" width="140" height="140" alt="Vehicle Rentals" />
</p>

<h1 align="center">Vehicle Rentals</h1>

<p align="center">
    Vehicle rental management for <a href="https://github.com/fleetbase/fleetbase">Fleetbase</a> Fleet-Ops: bookings, an availability calendar, check-out and check-in, charges and invoicing.
</p>

---

This is a Fleetbase extension: a Laravel package (`fleetbase/rentals-api`, in `server/`) and an Ember engine (`@fleetbase/rentals-engine`, in `addon/`).

Install it from the Extensions page of your Fleetbase console. It is listed in the Fleetbase Extensions Registry as Vehicle Rentals.

## What it does

- **Today.** Pick-ups due, returns due, overdue returns and vehicles out, for the day.
- **Availability calendar.** Every rentable vehicle by day. Create, move and extend rentals by dragging. Overlapping bookings are refused; vehicles can be blocked for service.
- **Rate plans.** Hourly, daily, weekly and monthly prices, with a distance allowance, an excess rate and a default deposit.
- **Check-out and check-in.** Odometer, fuel, a checklist, photos, damage and signatures.
- **Rental agreement.** A PDF from your own template, or a stored reference to a contract issued on a government platform.
- **Charges, deposits and invoices.** Extras, late return, fuel, excess distance, damage, fines and tolls; charge presets; deposits received, applied or refunded. Closing raises the invoice in Ledger, or produces a statement of charges without it.
- **Renter records.** Licence and identity details with an expiry check, restricted and logged document access, and a retention period after which the documents and identity details are purged.
- **Reminders and emails.** Staff notices for pick-ups due, returns due, overdue returns, deposits to refund and licences expiring before the return; booking confirmation and return reminder emails to the customer.
- **Analytics.** A dashboard of rental figures, five reports (utilisation, revenue, hire register, damage and extra charges, overdue returns and deposits) with CSV export, and custom reports on the rental tables.
- **In Fleet-Ops.** A Rentals tab on every vehicle, a Rentals button on customers and contacts, and rental widgets for the Fleet-Ops and console dashboards.

## Requirements

- Fleetbase console 0.9 and `fleetbase/core-api` 2.0 or above
- Fleet-Ops 0.7.4 or above (`fleetbase/fleetops-api`, `@fleetbase/fleetops-engine`)
- PHP 8.2 or above, Node.js 18 or above
- Ledger is optional. With it a rental closes with an invoice; without it, with a statement of charges.

## Structure

```
├── addon          Ember engine: routes, controllers, components, utils
├── app            re-exports for components the console renders outside the engine
├── docs           listing text for the Fleetbase Extensions Registry
├── scripts        test and coverage runners
├── server
│   ├── config
│   ├── migrations
│   ├── src        Laravel package: provider, routes, permission schema, controllers
│   └── tests
├── tests          engine tests
├── translations
└── extension.json registry manifest
```

## Development

See [CONTRIBUTING.md](CONTRIBUTING.md).

```bash
composer install
composer test:unit
pnpm install
pnpm lint
```

## After installing

```bash
php artisan migrate
php artisan fleetbase:create-permissions
```

The extension adds the `rentals` permission service and three roles: Rental Manager, Rental Agent and Rental Viewer. Exporting a report needs `rentals export report` (Rental Manager). Custom reports use the console's own report permissions (`iam … report`), as Fleet-Ops' custom reports do.

## Scheduled commands

Both run from Laravel's scheduler, so the server's `schedule:run` cron must be on.

| Command | When | What it does |
|---|---|---|
| `rentals:remind` | every 15 minutes | Sends the reminders that are due. Each is sent once; a moved return time is reminded again. |
| `rentals:purge-documents` | daily, 03:30 | Removes document scans and blanks the licence and identity fields of renters whose retention period has passed and who have no rental still running. |

The retention period (Settings › Renter data, in days) counts from when the renter's latest rental closed or was cancelled. Staff notices go to the recipients chosen under Settings › Notifications.

## Licence

AGPL-3.0-or-later. See [LICENSE.md](LICENSE.md).
