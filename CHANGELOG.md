# Changelog

All notable changes to `goldnead/statamic-tickets` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this package adheres
to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Tag names, tag parameters, config keys,
permissions and published views are part of the public API from the first release.

## [0.2.0] - 2026-12-23

Run `php artisan migrate` after the update.

### Added

- Mollie Connect: a seller connects a Mollie account of their own, and the money for their tickets goes
  straight there. Refunds are taken from the same account. Sites can offer it from their own screens.
- `php please tickets:accounts`, hourly: notices when Mollie has finished checking a seller, or when
  a seller has withdrawn the access.

### Changed

- Requires `mollie/mollie-api-php` 3.0.1 (3.0.0 sends the metadata of a payment in the wrong form) and
  `goldnead/statamic-payments` 1.37, which can refund on connected accounts. With `goldnead/statamic-invoices` installed it has to be 2.11 or newer: older ones write an
  invoice in the site's name for what another seller sold.
- The seller of a sale is fixed once somebody has ordered.

### Fixed

- When the server broke off right after a payment and the order did not hear of it, the reservation
  ended a day later and the seats went back on sale. The tickets go out now with the next run of
  `tickets:release` after the reservation time.
- An overbooked order is done when the bank has taken all of the money back.
- A sale could be given a seller of another brand by a request that did not come from the form.

## [0.1.0] - 2026-12-23

### Added

- Ticket sales for the dates of `goldnead/statamic-events`: a number of seats, ticket types with
  prices, quotas and sale periods, and free tickets.
- An order page, payment through `goldnead/statamic-payments`, and tickets by e-mail with one code each.
- Seats that cannot be oversold, tested with simultaneous buyers on MySQL and PostgreSQL.
- Check-in in the browser of a phone, by camera or by name. Every ticket works once.
- Refunds for single tickets, whole orders and everybody at a cancelled date. A ticket is blocked at
  once and cancelled when the provider confirms the refund; one that fails makes it valid again.
- A mark on orders somebody has to look at: refund failed, refund came back, paid twice, message not sent.
- E-mails to ticket holders when a date is moved or cancelled.
- Sellers: every sale names who sells and whose money it is.
- A guest list as CSV, and the removal of names from past orders.
- The `{{ tickets }}` tag.
- German and English.
