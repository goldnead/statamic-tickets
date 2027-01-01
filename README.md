<!-- statamic:hide -->

# Statamic Tickets

> Sell tickets for your own events on your own site, send them by e-mail, and check guests in with a phone.

<!-- /statamic:hide -->

You enter how many seats there are and what they cost. Guests order and pay on your site and get
their tickets by e-mail. At the door somebody opens a link on a phone and scans. There is no
ticketing platform in between and no fee per ticket, apart from what your payment provider takes.

- **No seat is sold twice.** The seat count is one conditional update in the database, not a check
  followed by a sale. The test suite lets 30 buyers go for 10 seats at the same moment, on MySQL and
  on PostgreSQL.
- **Seats are held while somebody pays** and go back on sale only when that payment can no longer
  arrive.
- **Every ticket opens the door once,** even with two phones at two doors.
- **Refunds** for one ticket, one order or everybody. The money goes back, the ticket stops working
  and the seat is free again.
- **When a date moves or is cancelled,** everybody with a ticket gets an e-mail.

## Requirements

| | |
|---|---|
| PHP | 8.2+ |
| Laravel | 12.40+ or 13 |
| Statamic | 6.0+ |
| Database | MySQL 8 or PostgreSQL. SQLite works for small sites. MariaDB is not tested. |
| Packages | [`statamic-events`](https://github.com/goldnead/statamic-events) for the dates, [`statamic-payments`](https://github.com/goldnead/statamic-payments) for the money, [`statamic-brand-context`](https://github.com/goldnead/statamic-brand-context) for the sender. Composer installs all three. |

Two things have to run on the server:

- **The scheduler** (`php artisan schedule:run` every minute). It puts unpaid seats back on sale.
- **A queue worker**, unless your queue is `sync`. It sends the e-mails and the refunds.

## Installation

```bash
composer require goldnead/statamic-tickets
php artisan migrate
```

Then set up your payment provider as described in `statamic-payments`. Free tickets need none.

### Updating

Stop the queue worker first and let it finish what it is doing. A worker that still runs the old version
cannot read the jobs of the new one, and old and new must not write to the same orders.

```bash
php artisan down
# stop the queue worker
composer update goldnead/statamic-tickets --with-dependencies
php artisan migrate
# start the queue worker
php artisan up
```

If you have published the views or the translations, your copies stay as they are. The `CHANGELOG.md` names
the ones that have changed. Take the changes over before `php artisan up`.

## Usage

### The first sale

1. **Content → Events:** create the event and its date, if they do not exist yet.
2. **Content → Tickets → Sellers:** enter who sells. Name, address and e-mail address appear on the
   order page and in the e-mails. Turn on "The payment account of this site belongs to this seller"
   if the account in `statamic-payments` is theirs. If not, see [Sellers and money](#sellers-and-money).
3. **Content → Tickets → Create sale:** choose the date, enter the seats and the ticket types.

The sale's screen shows two links. One is the order page for your guests. It is also written to the
date as its ticket link, so every place that already prints that link leads to the sale. The other
is the check-in link for the people at the door.

### At the door

Send the check-in link to whoever stands there. It needs no app and no login. Guests are found by
camera or by name. The link works until a day after the date. If it reaches the wrong person, create
a new one on the sale's screen and the old one stops working.

Once the date has been called off, nobody is checked in any more. Whoever was checked in before that is
left out of **Refund everybody**. If that money is to go back as well, take the check-in back at the
door, or refund the ticket on the payments screen.

The phone needs a network connection. For a hall without one, print the guest list beforehand
(**⋯ → Guest list as CSV**).

### Sellers and money

A site can sell for more than one organiser. Each sale belongs to a seller, and a seller without a
payment account can only offer free tickets. Their money never goes to the site's account instead.

If the seller is you, the account in `statamic-payments` is enough. For everybody else there is
**Mollie Connect**: they connect a Mollie account of their own, and what a guest pays goes straight
to them. It never passes through your account, and the site takes no fee from it.

Set this up once per site:

1. Create an app in your Mollie dashboard, under **Developers → Your apps**. The redirect URL is
   `https://your-site.tld/tickets/mollie/callback`, exactly as written, with your domain.
2. Enter the two keys Mollie shows you:

```dotenv
TICKETS_MOLLIE_CLIENT_ID=app_…
TICKETS_MOLLIE_CLIENT_SECRET=…
TICKETS_MOLLIE_TEST=true   # test payments only; remove it to go live
```

Then choose **⋯ → Connect Mollie account** in the list of sellers. Mollie asks the seller to log in
and agree. Mollie checks new customers, which can take a few days. Until that is done the list says
so, and paid tickets go on sale by themselves afterwards.

The keys to a connected account are stored encrypted with your `APP_KEY`. If you change it, keep the
old one in `APP_PREVIOUS_KEYS`, or they cannot be read any more. An account cannot be disconnected or
swapped while it is needed: until the dates with tickets sold are over and every payment and refund is
done, at the latest a year after the last payment or refund request, because Mollie refunds nothing
older than that. For the same reason a sale keeps its seller once somebody has ordered.

`statamic-invoices` writes no invoice for these payments. The sale is the seller's, and so is the
invoice. The revenue figures of `statamic-payments` leave them out as well.

**From a screen of your own.** If sellers manage themselves on your site, send them to Mollie from
there. Check first that the person may act for this seller:

```php
return redirect()->away(app(\Goldnead\Tickets\MollieConnect::class)->url($seller, route('my.settings')));
```

They come back to the address you give, with `success` or `error` in the session.
`$seller->accountState()` is `site`, `ready`, `waiting`, `lost` or `none`.

### On your site

```antlers
{{ events:upcoming }}
    <h3>{{ event:title }}, {{ starts_at format="d.m.Y H:i" }}</h3>

    {{ tickets :occurrence="id" }}
        {{ if on_sale && ! sold_out }}
            <a href="{{ url }}">Tickets</a>, {{ free }} seats left
        {{ elseif sold_out }}
            Sold out
        {{ /if }}
    {{ /tickets }}
{{ /events:upcoming }}
```

| Variable | |
|---|---|
| `url` | the order page |
| `on_sale`, `sold_out` | whether anybody can buy right now, and whether everything is gone |
| `free`, `capacity` | seats |
| `seller` | the seller's name |
| `types` | a list with `name`, `description`, `price`, `price_cent`, `on_sale`, `free`, `sold_out` |
| `no_results` | true when the date has no sale |

On a statically cached page the numbers are those of the moment it was cached. Put
`{{ nocache }}` around the tag to keep them fresh. The order page itself is never cached.

**The look.** The order pages come in a plain layout. Set `layout` to use your own, for example
`'layout' => 'layout'`. The page arrives there as `template_content`. To change the pages
themselves, publish the views:

```bash
php artisan vendor:publish --tag=tickets-views
php artisan vendor:publish --tag=tickets-config
php artisan vendor:publish --tag=tickets-translations
```

## Settings

The keys marked with * can be changed in the Control Panel under **Tickets → Settings**.

| Key in `config/tickets.php` | Default | |
|---|---|---|
| `route_prefix` | `tickets` | First part of the public addresses. E-mails already sent link there, so change it before the first sale. |
| `layout` | `null` | Your own layout around the order pages. |
| `hold_minutes` * | `15` | How long seats are held while somebody pays. |
| `hold_max_hours` * | `24` | Some payments cannot be closed, a bank transfer for example. Their seats go back on sale after this time. |
| `max_per_order` * | `10` | Tickets per order, unless the sale has its own number. |
| `retention_days` * | `90` | Names and e-mail addresses are removed from orders this many days after the date. `0` keeps them. |
| `terms_url` *, `privacy_url` * | `null` | Linked above the order button. |
| `cp.per_page` | `50` | Orders per page in the Control Panel. |

### Refunds

A ticket stops working at the door the moment you refund it. It is cancelled, and its seat goes back
on sale, when the payment provider confirms that the money is on its way. With Mollie that is usually
the next working day. Until then the order says "refund under way", and a second refund of the same
order has to wait.

If the refund fails, the ticket is valid again, the order is marked and the seller gets an e-mail. If
nobody knows whether the money went (the connection broke in the middle), the ticket stays blocked
and the order says "refund unclear". Within the hour, or when you try again after 15 minutes, the
package asks the provider and sorts it out.

A refund started on the payments screen is followed as well: it closes the door at once for the tickets
of that kind whose refund has failed before, or else for the newest unused ones. One made in the
provider's own dashboard cancels the tickets when it returns the whole amount. Any smaller amount, such
as 5 € for a bad seat, leaves them valid.

**Refund here and not in Mollie's dashboard.** Mollie says nothing about a refund made there until it is
carried out, usually on the next working day, and until then the tickets open the door. Somebody who
comes in on one of them is found afterwards: the order says "money returned, ticket already used".

A ticket somebody has come in on is never cancelled, and its seat is not sold again. If its money goes
back all the same, by a refund on the payments screen or by the bank, the order says "money returned,
ticket already used". If the check-in was a wrong tap, taking it back cancels the ticket.

If a refund comes back after days (a closed account, for example), the tickets stay cancelled, because
their seats may be sold. The order says "refund came back" and the seller gets an e-mail. Refund the
same kind of ticket once more on the payments screen, or pay by bank transfer and mark it as done. Not
both: the payments screen does not know what was paid by hand and still offers the refund.

A red mark such as "refund failed" or "paid twice" stays on an order until that money has gone back or
somebody picks **Mark as done**. A refund of another ticket does not take it off. If the buyer is still owed money, the mark says how much. Pay all of it
before you mark it as done: that amount is noted as paid, and nobody is asked for it again. After a
refund without a ticket, such as those 5 € for a bad seat, it names none, because only you know what
that one was for.

### Overbooked orders

If a payment arrives after its seats went back on sale, the buyer still gets seats if there are any.
If there are none, the order is marked "overbooked, please refund", the buyer and the seller each
get an e-mail, and you refund it with one click. Nobody gets a ticket without a seat. If a part of the
money went back in the provider's own dashboard, return the rest there as well.

The same happens with a payment that arrives after the date has been called off. The order says "please
refund" then, also when you have pressed **Refund everybody** before.

## Permissions

| Permission | |
|---|---|
| `view tickets` | see sales and orders, download the guest list |
| `manage tickets` | create and change sales and sellers, send tickets again, see the check-in link |
| `refund tickets` | cancel tickets and send money back |
| `manage tickets settings` | the settings screen |

## Personal data

An order holds a name and an e-mail address, and `tickets:forget` removes both after
`retention_days`. With [`statamic-accounts`](https://github.com/goldnead/statamic-accounts)
installed, a person's orders are part of their data export and of the deletion of their account.
Payment data is kept by `statamic-payments` under its own rules.

## Commands

| | |
|---|---|
| `php please tickets:release` | ends reservations whose time is up and refunds that came to nothing; runs every minute |
| `php please tickets:refunds` | asks the payment provider what became of open refunds; runs hourly |
| `php please tickets:accounts` | asks Mollie whether connected sellers can be paid; runs hourly |
| `php please tickets:forget` | removes names from past orders; runs daily |

## Limits

- Seats are counted, not numbered. There is no seating plan.
- One sale per date, one currency per site. After a change of the currency the revenue of earlier sales
  is shown in the new one.
- Check-in needs a network connection.
- Invoices are not part of this package.

## Uninstalling

Download the guest lists you want to keep. Then `composer remove goldnead/statamic-tickets` and drop
the tables `event_tickets`, `ticket_orders`, `ticket_types`, `ticket_sales` and `ticket_sellers`, in
this order. Events and payments stay as they are.

## Development

```bash
composer test                                  # SQLite, without the tests for simultaneous buyers
vendor/bin/pest -c phpunit.mysql.xml           # everything, on MySQL (see the comment in the file)
composer lint && composer analyse
npm run build                                  # Control Panel and check-in script
```

## Licence

Proprietary. See [LICENSE.md](LICENSE.md). The check-in page contains
[jsQR](https://github.com/cozmo/jsQR) under the Apache License 2.0.
