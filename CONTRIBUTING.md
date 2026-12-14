# How to contribute

## Installation

* `git clone https://github.com/fleetbase/vehicle-rentals`
* `cd vehicle-rentals`
* `pnpm install`
* `composer install`

## Linting

* `pnpm lint` and `pnpm lint:fix` for the engine
* `composer test:lint` and `composer lint` for the server

## Running tests

* `composer test:unit` runs the server tests
* `composer coverage:baseline` writes `coverage/clover.xml` and prints a summary
* `ember test` runs the engine tests

## Working on it inside a Fleetbase checkout

Link the package into the console and the API of a local [fleetbase/fleetbase](https://github.com/fleetbase/fleetbase) checkout:

* console: add `"@fleetbase/rentals-engine": "link:../packages/rentals"` to `console/package.json`, then `pnpm install`
* API: add a `path` repository for the package to `api/composer.json`, then `composer require fleetbase/rentals-api`

## Pull requests

Open pull requests against the current `release/v*` branch, or `main` when there is none. Releases are cut by merging a release branch into `main`; see the comments in `.github/workflows/release.yml`.
