<?php

use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Catalogue;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Jobs\SendTickets;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Mail\TicketsMail;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Support\Quote;
use Illuminate\Support\Facades\Mail;

it('sells tickets from the choice to the e-mail', function () {
    Mail::fake();
    $sale = $this->sale(['note' => 'Einlass ab 18 Uhr']);
    [$regular, $reduced] = $sale->types;

    $this->get($sale->url())->assertOk()
        ->assertSee('Winterkonzert')->assertSee('Stadtkirche')->assertSee('15,00 €')->assertSee('9,50 €')->assertSee('Einlass ab 18 Uhr')
        ->assertHeader('X-Statamic-Uncacheable', 'true')->assertHeader('Cache-Control', 'no-store, private');

    $wanted = [$regular->uuid => 2, $reduced->uuid => 1];

    // § 312j BGB: what, how much, who, and the words on the button.
    app()->setLocale('de');
    $page = $this->get($sale->url(['t' => $wanted]))->assertOk()
        ->assertSee('2 × Normalpreis')->assertSee('39,50 €')->assertSee('Chor Klangfarben e. V.')->assertSee('Musterweg 1, 76131 Karlsruhe')
        ->assertSee('kein Widerrufsrecht')->assertSee('Zahlungspflichtig bestellen');
    preg_match('/name="seen" value="(\w+)"/', (string) $page->getContent(), $match);

    $this->post(route('tickets.sale.order', $sale->uuid), ['t' => $wanted, 'seen' => $match[1], 'name' => 'Gerda Gast', 'email' => 'gerda@example.test'])
        ->assertRedirect('https://pay.test/'.$this->provider->lastId());

    $order = $this->lastOrder();
    expect($order->status)->toBe(OrderStatus::Held)
        ->and($sale->fresh()->taken)->toBe(3)
        ->and($this->provider->payments[$this->provider->lastId()]['payload']['amount'])->toBe(['currency' => 'EUR', 'value' => '39.50'])
        ->and($this->provider->payments[$this->provider->lastId()]['payload']['redirectUrl'])->toBe($order->url());

    $this->get($order->url())->assertOk()->assertSee('noch offen')->assertDontSee('<svg', false);
    Mail::assertNothingSent();

    $this->providerSays(Payment::STATUS_PAID);

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->validTickets()->count())->toBe(3)
        ->and($order->validTickets()->whereNull('mailed_at')->count())->toBe(0);
    Mail::assertSent(TicketsMail::class, fn (TicketsMail $mail) => $mail->hasTo('gerda@example.test') && $mail->hasReplyTo('chor@example.test'));
    $this->get($order->url())->assertOk()->assertSee('<svg', false);

    // Providers repeat themselves.
    $this->providerSays(Payment::STATUS_PAID);
    Mail::assertSent(TicketsMail::class, 1);
    expect($sale->fresh()->taken)->toBe(3);
});

it('hands out free tickets without a payment provider', function () {
    Mail::fake();
    // No account at all: free tickets are what this seller can do.
    $sale = $this->sale(['seller_id' => $this->seller(['payout' => null])->id], [['name' => 'Eintritt frei', 'price_cent' => 0]]);

    $next = $this->order($sale, [2]);

    expect($next)->toBe($this->lastOrder()->url())
        ->and($this->lastOrder()->status)->toBe(OrderStatus::Paid)
        ->and($this->provider->payments)->toBe([]);
    Mail::assertSent(TicketsMail::class, 1);
});

it('never sends the money of a seller without an account to the site', function () {
    $sale = $this->sale();
    $sale->seller->update(['payout' => null]);

    $this->order($sale, [1]);
})->throws(OrderRefused::class);

it('sells only what was on the screen, from whom, and for how much', function (Closure $change) {
    $sale = $this->sale();
    $wanted = [$sale->types[0]->uuid => 1, $sale->types[1]->uuid => 1];
    $seen = Quote::for($sale, $wanted)->seen();
    // The page is open, and somebody works in the Control Panel.
    $change->call($this, $sale);

    $this->post(route('tickets.sale.order', $sale->uuid), ['t' => $wanted, 'seen' => $seen, 'name' => 'G', 'email' => 'g@example.test'])
        ->assertRedirect()->assertSessionHas('tickets.problem', __('tickets::public.refused.changed'));

    expect(Order::query()->count())->toBe(0)->and($sale->fresh()->taken)->toBe(0)
        ->and(__('tickets::public.refused.changed'))->not->toContain('tickets::');
})->with([
    'a price' => [fn ($sale) => $sale->types[0]->update(['price_cent' => 1600])],
    'two prices, and the same total' => [function ($sale) {
        $sale->types[0]->update(['price_cent' => 950]);
        $sale->types[1]->update(['price_cent' => 1500]);
    }],
    'the currency' => [fn () => config(['statamic-payments.currency' => 'CHF'])],
    'the seller' => [fn ($sale) => $sale->update(['seller_id' => $this->seller(['name' => 'Anderer Chor'])->id])],
    'the date' => [fn ($sale) => $sale->occurrence->reschedule($sale->occurrence->starts_at->addDay())],
    'the clock' => [fn ($sale) => $sale->occurrence->event->update(['timezone' => 'Europe/London'])],
    'the time of day' => [fn ($sale) => $sale->occurrence->update(['all_day' => true])],
    'the note' => [fn ($sale) => $sale->update(['note' => 'Nur Stehplätze'])],
]);

it('refuses what cannot be bought', function (array $change, array $wanted, string $reason) {
    $sale = $this->sale(['capacity' => 5, 'max_per_order' => 4], [
        ['name' => 'Normalpreis', 'price_cent' => 1500],
        ['name' => 'Ermäßigt', 'price_cent' => 950, 'quota' => 2],
        ['name' => 'Frühbucher', 'price_cent' => 900, 'available_until' => now()->subDay()],
    ]);
    $sale->forceFill($change)->save();

    expect(fn () => $this->order($sale, $wanted))->toThrow(OrderRefused::class, __('tickets::public.refused.'.$reason, [
        'type' => $reason === 'type_sold_out' ? 'Normalpreis' : 'Ermäßigt', 'count' => 2, 'max' => 4,
    ]))->and(Order::query()->count())->toBe(0);
})->with([
    'closed' => [['is_open' => false], [1], 'closed'],
    'nothing chosen' => [[], [0, 0], 'empty'],
    'more than one order may hold' => [[], [5], 'too_many'],
    'more than the quota' => [[], [0, 3], 'type_left'],
    'early bird is over' => [[], [0, 0, 1], 'type'],
    'full' => [['taken' => 5], [1], 'type_sold_out'],
    'negative' => [[], [-1], 'quantity'],
]);

it('stops selling when the date is called off or has begun', function () {
    $sale = $this->sale();
    expect($sale->isOnSale())->toBeTrue();

    $sale->occurrence->update(['presale_starts_at' => now()->addDay()]);
    expect($sale->fresh()->isOnSale())->toBeFalse();

    $sale->occurrence->update(['presale_starts_at' => null]);
    $sale->occurrence->cancel();
    expect($sale->fresh()->isOnSale())->toBeFalse();

    $sale = $this->sale();
    $this->travelTo($sale->occurrence->starts_at->addMinute());
    expect($sale->fresh()->isOnSale())->toBeFalse();
});

it('makes one order of a double click', function () {
    $sale = $this->sale();

    $first = $this->order($sale, [2]);
    $second = $this->order($sale, [2]);

    expect($second)->toBe($first)->and(Order::query()->count())->toBe(1)->and($sale->fresh()->taken)->toBe(2);
});

it('does not tell somebody that their own seats are gone', function () {
    $sale = $this->sale(['capacity' => 2]);
    $type = $sale->types[0]->uuid;
    $seen = Quote::for($sale, [$type => 2])->seen();
    $browser = fn (string $letter) => $this->withCookie(config('session.cookie'), str_repeat($letter, 40));
    $buy = fn (string $letter) => $browser($letter)->post(route('tickets.sale.order', $sale->uuid), [
        't' => [$type => 2], 'seen' => $seen, 'name' => 'G', 'email' => 'g@example.test',
    ]);

    // The last two seats, clicked twice.
    $address = $buy('a')->assertRedirectContains('https://pay.test/')->headers->get('Location');
    $buy('a')->assertRedirect($address);
    $browser('a')->get($sale->url())->assertOk()->assertDontSee(__('tickets::public.refused.sold_out'));

    // For everybody else they are.
    $buy('b')->assertSessionHas('tickets.problem');
    $browser('b')->get($sale->url())->assertOk()->assertSee(__('tickets::public.refused.sold_out'));

    expect(Order::query()->count())->toBe(1)->and($sale->fresh()->taken)->toBe(2);
});

it('keeps the seats of the first click when the second one fails', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    // The first click is still talking to the provider.
    $this->lastOrder()->forceFill(['payment_id' => null])->save();
    Payment::query()->delete();
    $this->provider->isDown = true;

    expect(fn () => $this->order($sale, [2]))->toThrow(RuntimeException::class)
        ->and($this->lastOrder()->status)->toBe(OrderStatus::Held)
        ->and($sale->fresh()->taken)->toBe(2);
});

it('keeps the order when a payment nobody uses runs out', function () {
    $sale = $this->sale();
    $this->order($sale, [1]);
    $used = $this->provider->lastId();
    $this->order($sale, [1], 'browser-2');
    // The payment of a second click, left lying around.
    Payment::query()->where('provider_id', $this->provider->lastId())->firstOrFail()
        ->forceFill(['meta' => ['ticket_order' => Order::query()->oldest('id')->firstOrFail()->uuid]])->save();

    $this->providerSays(Payment::STATUS_EXPIRED);
    expect(Order::query()->oldest('id')->first()->status)->toBe(OrderStatus::Held);

    $this->providerSays(Payment::STATUS_PAID, $used);
    expect(Order::query()->oldest('id')->first()->status)->toBe(OrderStatus::Paid);
});

it('replaces the open order when somebody goes back and chooses again', function () {
    $sale = $this->sale();

    $this->order($sale, [4]);
    $this->order($sale, [1]);

    expect($sale->fresh()->taken)->toBe(1)
        ->and(Order::query()->orderBy('id')->pluck('status')->all())->toBe([OrderStatus::Released, OrderStatus::Held]);
});

it('keeps the open order when its payment cannot be closed', function () {
    $sale = $this->sale();
    $this->order($sale, [4]);
    $this->provider->closes = false;

    expect(fn () => $this->order($sale, [1]))->toThrow(OrderRefused::class, __('tickets::public.refused.still_open'))
        ->and($sale->fresh()->taken)->toBe(4);
});

it('gives the seats back when the payment cannot be started', function () {
    $sale = $this->sale();
    $this->provider->isDown = true;
    $wanted = [$sale->types[0]->uuid => 2];

    $this->post(route('tickets.sale.order', $sale->uuid), ['t' => $wanted, 'seen' => Quote::for($sale, $wanted)->seen(), 'name' => 'G', 'email' => 'g@example.test'])
        ->assertRedirect()->assertSessionHas('tickets.problem', __('tickets::public.refused.checkout'));

    expect($sale->fresh()->taken)->toBe(0)->and($this->lastOrder()->status)->toBe(OrderStatus::Released);
});

it('gives the seats back when the payment fails', function () {
    $sale = $this->sale();
    $this->order($sale, [2, 1]);

    $this->providerSays(Payment::STATUS_FAILED);

    expect($sale->fresh()->taken)->toBe(0)
        ->and($sale->types()->pluck('taken')->all())->toBe([0, 0])
        ->and(Ticket::query()->where('status', TicketStatus::Released->value)->count())->toBe(3);
    $this->get($this->lastOrder()->url())->assertOk();
});

it('ends a reservation when its time is up', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);

    $this->artisan('tickets:release')->assertSuccessful();
    expect($sale->fresh()->taken)->toBe(2);

    $this->travel(16)->minutes();
    $this->artisan('tickets:release')->assertSuccessful();

    expect($sale->fresh()->taken)->toBe(0)->and($this->provider->payments[$this->provider->lastId()]['status'])->toBe(Payment::STATUS_CANCELED);
});

it('keeps the seats of somebody who paid while the time ran out', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    // Paid, but the notice has not arrived.
    $this->provider->payments[$this->provider->lastId()]['status'] = Payment::STATUS_PAID;

    $this->travel(16)->minutes();
    $this->artisan('tickets:release');

    expect($this->lastOrder()->status)->toBe(OrderStatus::Paid)->and($sale->fresh()->taken)->toBe(2);
});

it('hands the tickets out later when the server broke off after the payment', function (array $payment) {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $this->lastOrder()->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now()] + $payment);

    $this->travel(26)->hours();
    $this->artisan('tickets:release')->assertSuccessful();

    expect($this->lastOrder()->status)->toBe(OrderStatus::Paid)
        ->and($this->lastOrder()->validTickets()->count())->toBe(2)->and($sale->fresh()->taken)->toBe(2);
})->with([
    'before payments noted the delivery' => [['fulfilled_at' => null]],
    'after it did' => [['fulfilled_at' => now()]],
]);

it('waits for a payment nobody can close, but not for ever', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $this->provider->closes = false;

    $this->travel(2)->hours();
    $this->artisan('tickets:release');
    expect($sale->fresh()->taken)->toBe(2);

    $this->travel(24)->hours();
    $this->artisan('tickets:release');
    expect($sale->fresh()->taken)->toBe(0);

    // The transfer arrives two days later and there is still room.
    $this->travel(24)->hours();
    $this->providerSays(Payment::STATUS_PAID);
    expect($this->lastOrder()->status)->toBe(OrderStatus::Paid)->and($sale->fresh()->taken)->toBe(2);
});

it('says so when money arrives for a hall that is full', function () {
    Mail::fake();
    $sale = $this->sale(['capacity' => 2]);
    $this->order($sale, [2], 'late');
    $late = $this->provider->lastId();
    $lateOrder = $this->lastOrder();
    $this->provider->closes = false;
    $this->travel(26)->hours();
    $this->artisan('tickets:release');

    $this->paidOrder($sale, [2], 'quick');
    $this->providerSays(Payment::STATUS_PAID, $late);

    expect($lateOrder->fresh()->status)->toBe(OrderStatus::Overbooked)
        ->and($sale->fresh()->taken)->toBe(2)
        ->and(Ticket::query()->where('status', TicketStatus::Valid->value)->count())->toBe(2);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'overbooked' && $mail->hasTo('gast@example.test'));
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'overbooked_seller' && $mail->hasTo('chor@example.test'));
    $this->get($lateOrder->url())->assertOk()->assertDontSee('<svg', false);
});

it('asks the seller of a full hall only for what the bank has not taken yet', function () {
    Mail::fake();
    $sale = $this->sale(['capacity' => 2]);
    $this->order($sale, [2], 'late');
    $late = $this->lastOrder();
    $this->provider->closes = false;
    $this->travel(26)->hours();
    $this->artisan('tickets:release');
    $this->paidOrder($sale, [2], 'quick');

    // The first we hear of the payment is that the bank has taken a part of it back.
    $late->payment()->forceFill(['status' => Payment::STATUS_PAID, 'paid_at' => now()])->save();
    app(Chargebacks::class)->record($late->payment(), 'chb_1', 1000);
    event(new PaymentPaid($late->payment()));

    expect($late->fresh()->status)->toBe(OrderStatus::Overbooked)->and($late->fresh()->problem)->toBe('rest_owed');
    foreach (['overbooked', 'overbooked_seller'] as $kind) {
        Mail::assertSent(Notice::class, function (Notice $mail) use ($kind) {
            $text = $mail->content()->with['text'];

            return $mail->kind === $kind && str_contains($text, Money::display(2000, 'EUR')) && ! str_contains($text, Money::display(3000, 'EUR'));
        });
    }
});

it('keeps the sale when the e-mail cannot be sent', function () {
    $sale = $this->sale();
    config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nonsense']]);

    $order = $this->paidOrder($sale, [1]);

    expect($order->status)->toBe(OrderStatus::Paid)->and($order->tickets[0]->mailed_at)->toBeNull();
});

it('does not take the tickets as sent to an address that was corrected meanwhile', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    $order->tickets()->update(['mailed_at' => null]);
    $this->mock(BrandMailer::class)->shouldReceive('send')->once()->andReturnUsing(function () use ($order): bool {
        // The mail server takes its time.
        $order->update(['email' => 'right@example.test']);

        return true;
    });

    dispatch_sync(new SendTickets($order->id));

    expect($order->fresh()->email)->toBe('right@example.test')->and($order->tickets()->value('mailed_at'))->toBeNull();
});

it('sells a ticket at no other till of the site', function () {
    $sale = $this->sale();

    expect(app(Catalogue::class)->find('ticket:'.$sale->types[0]->uuid))->toBeNull();
});
