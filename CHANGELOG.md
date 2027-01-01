# Changelog

All notable changes to `goldnead/statamic-tickets` are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this package adheres
to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Tag names, tag parameters, config keys,
permissions and published views are part of the public API from the first release.

## [Unreleased]

### Fixed

- The screen of a sale could show "-1 reserved" for a moment when somebody bought while it loaded.
- The README and the two messages about a connected Mollie account now say that it is let go a year
  after the last payment or refund request at the latest.

## [0.2.1] - 2026-12-27

Stop the queue worker before the update, run `php artisan migrate`, and start it again. A worker that
still runs 0.2.0 cannot read the e-mails 0.2.1 puts in the queue. The README has the steps under
"Updating".

If you have published the views or the translations, these have changed:

- `public/order-form.blade.php` has to send the field `seen`, or nobody can order.
- `public/order.blade.php` shows no codes and does not lead to a new order when the date has been called off.
- `public/door.blade.php` says that the date has been called off.
- `mail.php`: `moved`, `called_off`, `overbooked`, `overbooked_seller`, `refund_failed_seller` and
  `refund_came_back_seller`. The old texts promise things that are not true for everybody.
- `public.php`: `status.released`. The old text says that nothing was charged.
- `cp.php`: `action.settle_confirm`, `refund.refused` and `refunded`. The first one matters most: **Mark as
  done** can note money as paid now, and only the new text says which order and how much.

If somebody had paid an order twice under 0.2.0, "paid twice" shows up on it after the update, also when it had
been marked as done before. 0.2.0 did not note which payment that was about. If the money has gone back by
hand already, pick **Mark as done** once more.

### Changed

- A payment that arrives after the date has been called off gets no tickets any more. The order is marked
  "please refund", and the buyer and the seller each get an e-mail.
- An order that 0.2.0 marked "refund failed" shows that on each of its tickets after the update, because
  0.2.0 did not note which one it was. The mark stays until somebody picks **Mark as done** or all of them
  are refunded.
- A ticket remembers which refund it went with. When that refund fails after all, exactly this ticket is
  marked, and not another one of the same kind.
- An order can have more than one problem. The worst one is shown, and the next one comes up when it is
  done.
- **Mark as done** names the problem it is about. If anything has happened to the order in the meantime,
  or a refund is still under way, nothing is marked, and you are asked to look again.
- When the buyer is still owed money, the red mark says how much. **Mark as done** takes that amount as paid.
  It is not on offer while a refund is open that decides about it, and it names every order it is for.
- A ticket somebody has come in on stays valid when its money goes back, and its seat is not sold
  again. The order is marked "money returned, ticket already used". Taking the check-in back cancels
  the ticket.
- Once a date has been called off, nobody is checked in any more. The check-in link still takes a check-in
  back. **Refund everybody** says how many tickets it leaves out because somebody has come in on them.
- Whether a ticket has been sent is noted on the ticket and no longer on the order.
- The order form sends `seen` instead of `total`: a fingerprint of the seller, the date, the tickets, the
  prices and the currency on the page. A published copy of `order-form.blade.php` needs that field.

### Fixed

- When somebody was still paying while the date was called off, their order ended up paid after **Refund
  everybody** had been pressed. The buyer was promised a refund, and nobody told the seller.
- The page of an unpaid order still led to the payment, or to a new order, after the date had been called off.
- The page of an order whose reservation had ended said that nothing was charged, and offered a new order, also
  when a bank transfer was on its way. It says now what happens to that money.
- The personal data of an account left out that a date had been called off or a refund was under way.
- The guest list as CSV called tickets valid after the date had been called off.
- `tickets:forget` removed the name and the address from an order whose date had been called off and whose
  money had not gone back yet.
- When a date was moved and moved back before the e-mails went out, everybody got one about a move from the
  old time to the same time.
- The page of an order still showed the entry codes after the date had been called off. The door let people
  in on them, and **Refund everybody** then left those tickets out.
- A ticket whose refund was under way while the e-mail with the tickets went out, and failed later, was
  never sent, and the order did not say so.
- The mark for tickets that were not sent also stood on orders with nothing left to send.
- The e-mail about a date that has been called off promised a refund for free tickets as well, and when the
  money was back already. The one about a refund that failed said that the tickets are good again, also when
  their date had been called off.
- When the seller, the date, the currency or the price of a single ticket changed while somebody had the
  order form open, they ordered something else than the page said. They are asked to look again now.
- A second phone at the door that still showed an old check-in could take back a newer one, and the ticket
  let somebody in twice. Only the check-in on the screen is taken back now.
- Taking a check-in back within a minute after a refund on the payments screen could move the refund from
  the unused ticket to this one.
- An overbooked order of which the bank took back a part asked for a refund forever, and the button could
  not send it. It is marked "bank took back a part, please refund the rest" now, and **Mark as done** ends it.
- The list only counted refunded tickets. It says how much of an order has gone back now, also when it was
  overbooked, when the bank took the money, or when somebody paid by hand.
- The list said "paid" while a refund was under way for a ticket that had been cancelled before, or for the
  second of two payments. It said "overbooked, please refund" when nobody knew whether that refund had gone
  through. It says "refund under way" or "refund unclear" now, so that nobody pays by hand as well.
- A refund whose answer was lost stayed "unclear" until it was through, although the provider had said in the
  meantime that it was working on it.
- When the bank had taken back a part of a payment before the order turned out to be overbooked, the e-mails
  still promised the buyer, and asked of the seller, the whole amount.
- An e-mail that asks the seller for a refund and was stuck in the queue is no longer sent when the refund
  has been made or started in the meantime, and it asks for the rest when a part has. The one about a new time is not sent
  either when the date has been called off or the tickets have been refunded since.
- When a refund failed and another ticket of the same order was refunded after that, the mark "refund failed"
  went away, and nobody was reminded of the first ticket. It stays now until that ticket is refunded or
  somebody marks it as done, and the next refund on the payments screen takes that ticket first.
- When somebody paid an overbooked order by hand while a refund of it was being sent, or was waiting for its
  turn in a refund for many orders, the money could go out twice.
- When a refund came back, the e-mail to the seller said that all tickets of the order stay cancelled, also
  those that were still good. It names the ones it was for now.
- An e-mail that was stuck in the queue still promised the buyer a refund that had come back in the meantime,
  or sent the entry codes after the date had been called off. **Send tickets again** is not on offer any more
  for a date that has been called off.
- E-mails to a seller that were stuck in the queue went to the old address after it had been corrected.
- When the address of an order was corrected while its tickets were being sent to the old one, they counted as
  sent to the new one.
- When a seller connected another Mollie account while the old one was being checked, facts about the old one
  could be noted for the new one.
- The e-mail about a new time said that the tickets stay valid, also when a refund of them was under way.
- When the bank took back a second payment without saying how much, the order stayed "paid twice".
- **Send tickets again** could write an old address back into an order that had been corrected or erased
  while the form was open. Nothing is sent now, and you are asked to look again.
- When somebody came in on the ticket that was chosen in the refund dialog before the dialog was sent, the
  other tickets of the order were refunded instead. Nothing is refunded now, and you are asked to choose
  again. The dialog lists the ticket of an order with a single one as well.
- **Send tickets again** also sent the code of a ticket whose refund was under way. The page of the order
  showed it as well for up to a minute, when the refund was started on the payments screen.
- PostgreSQL: every failed payment on the site that was not for tickets ended in a database error.
- When the server broke off right after a payment for an order whose reservation had ended, the buyer
  got neither tickets nor money back, and nobody was told. The next run of `tickets:release` hands the
  tickets out or marks the order as overbooked. Other orders get their tickets a minute after such a
  crash and no longer only when the reservation time is over.
- Tickets that were refunded or charged back before they had been handed out could end up valid.
- Two people who refunded the same order at the same moment, one on the ticket screen and one on the
  payments screen, could send the money for one ticket twice.
- A refund started on the payments screen closed the door for its ticket only within a minute, and not at
  all while another ticket of the same order was marked.
- When the server broke off right after a chargeback or a full refund in the provider's dashboard, or
  something else on the site failed over the chargeback, the tickets still opened the door. The door
  looks at the payment itself now, and `tickets:release` catches up on what was missed.
- When the bank took back only a part of the money, the tickets were gone and nobody was told about the
  rest. The order is marked "bank took back a part, please refund the rest", once no refund is
  under way any more.
- An overbooked order whose refund came back stayed overbooked after somebody had paid by hand, and the
  money could be sent once more.
- A refund whose answer was lost could cancel another ticket than the chosen one after a second try. The
  provider is asked about the first refund now before a second one is possible.
- The guest list as CSV called a ticket valid while its refund was under way. It says so now.
- When a refund of the second of two payments came back, nobody was told that the buyer had paid twice
  again. Nor was anybody when the server broke off right after the second payment, or when the bank took
  back a part of it. "Paid twice" goes once the seller has nothing left of it, and does not come back
  after it was marked as done.
- After a refund that came back, a chargeback left "refund came back" on the order, although the bank had
  taken the money. Whoever paid by hand then paid twice.
- A connected Mollie account can no longer be disconnected while a refund of it is under way, whatever
  became of the tickets, or on the later days of a date that lasts for several.
- When an order was paid and refunded before it heard of either, its seats stayed reserved for a day.
- Taking a check-in back in the same moment as a chargeback could end in a database error.
- The revenue of a sale still counted used tickets whose money had gone back. It is what the seller still
  has for the tickets now, also after the bank took back only a part.
- When the refund of a used ticket came to nothing at the provider, nobody was told. The order is marked
  "refund failed" now, like for any other ticket, also when the server breaks off while it is noted.
- A ticket whose refund never got to the provider stayed blocked for as long as a refund of another ticket
  of the same order was under way. The e-mail about a failed refund names the tickets it was for.
- A refund of the second of two payments whose answer was lost is looked up at the provider every hour,
  like any other.
- **Refund everybody** said nothing about orders with an earlier refund still under way, whose other
  tickets were not refunded. It says how many have to wait.
- `tickets:forget` keeps the name of a buyer while a refund is under way.
- An overbooked order could not be refunded any more after a part of it had been.
- When the e-mail about a refund could not be sent, the refund was shown as failed.
- After a double click whose first request failed, the second one could lead to a payment page for
  seats that were on sale again.

## [0.2.0] - 2026-12-23

Run `php artisan migrate` after the update.

### Added

- Mollie Connect: a seller connects a Mollie account of their own, and the money for their tickets goes
  straight there. Refunds are taken from the same account. Sites can offer it from their own screens.
- `php please tickets:accounts`, hourly: notices when Mollie has finished checking a seller, or when
  a seller has withdrawn the access.

### Changed

- Requires `mollie/mollie-api-php` 3.5 (older ones refuse a refund without a description) and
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
