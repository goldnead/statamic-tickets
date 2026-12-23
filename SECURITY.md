# Security Policy

## Supported versions

The latest minor release receives security fixes.

## Reporting a vulnerability

Please report privately to **info@adriangoldner.com** rather than in a public issue. Include the
version, what an attacker can reach, and the smallest reproduction you have.

## What this package exposes

These addresses work without a login, by design. Buyers and helpers at the door have no account.

- `/tickets/sale/{uuid}`: what is for sale, and the order form. Orders are limited to 20 a minute
  per visitor. The price is always taken from the database, never from the request.
- `/tickets/order/{uuid}`: one order with its tickets. The random UUID is the key, so the page is
  sent with `no-store`, `no-referrer` and `noindex`.
- `/tickets/door/{uuid}/{version}?signature=…`: check-in. The signature is the key. Whoever has the
  link can find guests by name and let them in, for this one date, until a day after it. "Create a
  new check-in link" on the sale's screen makes every earlier link stop working. These routes have
  no CSRF check, because they read no cookie.

A ticket code is 128 random bits. The Control Panel shows the last six characters only.

Everything in the Control Panel is behind `view tickets`, `manage tickets` or `refund tickets`, and
every lookup goes through the brand of the person who is signed in.

Card and bank details never reach this package. The buyer enters them at the payment provider.
