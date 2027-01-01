<?php

use Goldnead\BrandContext\Models\Brand;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\Actions\ResendTickets;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Jobs\SendTickets;
use Goldnead\Tickets\Mail\TicketsMail;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/** What the form sends. */
function saleForm(array $change = [], array $type = []): array
{
    return $change + [
        'capacity' => 80, 'is_open' => true, 'max_per_order' => null, 'note' => null,
        'types' => [$type + ['_id' => 'row-1', 'name' => 'Normalpreis', 'price' => '12,50', 'quota' => null, 'description' => null,
            'available_from' => null, 'available_until' => null, 'is_active' => true]],
    ];
}

it('creates a sale and puts its link on the date', function () {
    $this->signIn();
    $date = $this->date();
    $seller = $this->seller();

    $this->postJson(cp_route('tickets.store'), saleForm(['occurrence_id' => $date->id, 'seller_id' => $seller->id]))->assertOk();

    $sale = Sale::query()->firstOrFail();
    expect($sale->capacity)->toBe(80)->and($sale->types[0]->price_cent)->toBe(1250)->and($date->fresh()->tickets_url)->toBe($sale->url());

    foreach (['index', 'create'] as $page) {
        $this->get(cp_route('tickets.'.$page))->assertOk();
    }
    foreach (['show', 'edit'] as $page) {
        $this->get(cp_route('tickets.'.$page, ['ticketSale' => $sale->id]))->assertOk();
    }
});

it('refuses a sale that cannot work', function (array $change, array $type, string $field) {
    $this->signIn();
    $form = saleForm($change + ['occurrence_id' => $this->date()->id, 'seller_id' => $this->seller()->id], $type);

    $this->postJson(cp_route('tickets.store'), $form)->assertUnprocessable()->assertJsonValidationErrors($field);
    expect(Sale::query()->count())->toBe(0);
})->with([
    'no seats' => [['capacity' => 0], [], 'capacity'],
    'no types' => [['types' => []], [], 'types'],
    'a price in words' => [[], ['price' => 'zehn'], 'types.0.price'],
    'a negative price' => [[], ['price' => '-5'], 'types.0.price'],
]);

it('does not sell for a seller without an account', function () {
    $this->signIn();
    $form = saleForm(['occurrence_id' => $this->date()->id, 'seller_id' => $this->seller(['payout' => null])->id]);

    $this->postJson(cp_route('tickets.store'), $form)->assertUnprocessable()->assertJsonValidationErrors('types');
});

it('does not go below what is sold', function () {
    $this->signIn();
    $sale = $this->sale();
    $this->paidOrder($sale, [3]);
    $row = ['id' => $sale->types[0]->uuid];
    $save = fn (array $form) => $this->patchJson(cp_route('tickets.update', ['ticketSale' => $sale->id]), $form + ['seller_id' => $sale->seller_id]);

    $save(saleForm(['capacity' => 2], $row))->assertUnprocessable()->assertJsonValidationErrors('capacity');
    $save(saleForm([], $row + ['quota' => 2]))->assertUnprocessable()->assertJsonValidationErrors('types');
    // Leaves out the type three people have bought.
    $save(saleForm([], ['id' => $sale->types[1]->uuid]))->assertUnprocessable()->assertJsonValidationErrors('types');

    $save(saleForm(['capacity' => 3], $row))->assertOk();
    expect($sale->fresh()->taken)->toBe(3)->and($sale->types()->count())->toBe(1);
});

it('lists orders and says how much went back', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1, 1]);
    $list = fn (string $search = '') => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id, 'search' => $search]))->assertOk()->json('data');

    $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_cancel', 'selections' => [$order->id], 'values' => ['tickets' => [$order->tickets[1]->id]], 'context' => [],
    ])->assertOk();

    expect($list())->toHaveCount(1)
        ->and($list()[0]['refunded'])->toContain('9')->and($list()[0]['tickets'])->toBe('1 × Normalpreis')
        ->and($list('gerda'))->toHaveCount(1)->and($list(strtolower($order->number())))->toHaveCount(1)->and($list('niemand'))->toBe([]);
});

it('says how much of an overbooked order has gone back', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    $refunded = fn () => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0.refunded');
    expect($refunded())->toBeNull();

    refundOneOnThePaymentsScreen($order);
    expect($refunded())->toBe(__('tickets::cp.refunded', ['amount' => Money::display(1500, 'EUR')]));

    // And the bank takes a part of the rest.
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 500);
    expect($refunded())->toBe(__('tickets::cp.refunded', ['amount' => Money::display(2000, 'EUR')]));
});

it('says how much the buyer has back and what is still owed, whoever sent it', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $row = fn () => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0');
    $back = fn (int $cent) => __('tickets::cp.refunded', ['amount' => Money::display($cent, 'EUR')]);

    app(PaymentRefunds::class)->record($order->payment(), 500, 're_goodwill');
    expect($row()['refunded'])->toBe($back(500))->and($row()['problem'])->toBeNull();

    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1000);
    $question = $this->postJson(cp_route('tickets.orders.actions.bulk'), ['selections' => [$order->id], 'context' => []])->assertOk()->json();
    expect($row()['refunded'])->toBe($back(1500))
        ->and($row()['problem'])->toContain(Money::display(1500, 'EUR'))
        ->and(collect($question)->firstWhere('handle', 'tickets_settle')['confirmationText'])->toContain(Money::display(1500, 'EUR'));

    app(Refunds::class)->done($order, $order->fresh()->state());
    expect($row()['refunded'])->toBe($back(3000))->and($row()['problem'])->toBeNull();
});

it('takes it that all of the money is back when the bank does not say how much', function () {
    $this->signIn();
    $order = $this->paidOrder($this->sale(), [2]);

    app(Chargebacks::class)->record($order->payment(), 'chb_1');

    expect($this->getJson(cp_route('tickets.show', ['ticketSale' => $order->sale_id]))->assertOk()->json('data.0.refunded'))
        ->toBe(__('tickets::cp.refunded', ['amount' => Money::display(3000, 'EUR')]));
});

it('shows a refund that takes its time, and a problem until somebody has dealt with it', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $row = fn () => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0');
    $run = fn (string $action) => $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => $action, 'selections' => [$order->id], 'context' => [],
        'values' => ['tickets' => [$order->tickets[0]->id], 'seen' => [$order->id => $order->state()]],
    ]);
    $offered = fn () => array_column($this->postJson(cp_route('tickets.orders.actions.bulk'), ['selections' => [$order->id], 'context' => []])->assertOk()->json(), 'handle');

    expect($offered())->toContain('tickets_cancel')->not->toContain('tickets_settle');

    $this->provider->refundsLater = true;
    $run('tickets_cancel')->assertOk()->assertJsonPath('message', trans_choice('tickets::cp.action.refunding', 1));

    expect($row()['status'])->toBe(__('tickets::cp.refund_under_way'))->and($offered())->not->toContain('tickets_cancel');

    $order->flag('paid_twice');
    expect($row()['problem'])->toBe(__('tickets::cp.problem.paid_twice'))->and($offered())->toContain('tickets_settle');

    $run('tickets_settle')->assertOk();
    expect($row()['problem'])->toBeNull();
});

it('sends nobody to pay by hand while a refund is open, whatever it is for', function (Closure $given, string $status, Closure $later, bool $isOwed) {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $given->call($this, $order);
    $row = fn () => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0');
    $isOffered = fn () => in_array('tickets_settle', array_column($this->postJson(cp_route('tickets.orders.actions.bulk'), ['selections' => [$order->id], 'context' => []])->assertOk()->json(), 'handle'), true);

    expect($row()['status'])->toBe(__('tickets::cp.'.$status))->and($isOffered())->toBeFalse();

    $later->call($this, $order);
    // Once that is over, the money is there or a person has to see to it.
    expect($row()['status'])->not->toBe(__('tickets::cp.'.$status))->and($isOffered())->toBe($isOwed);
})->with([
    'a ticket whose first refund came back' => [function (Order $order) {
        app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
        $this->provider->settleRefund(failed: true);
        app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
        $this->provider->refundsLater = true;
        refundOneOnThePaymentsScreen($order);
    }, 'refund_under_way', function (Order $order) {
        app(PaymentRefunds::class)->releaseFailed($order->payment(), ['failed' => true] + $this->provider->refunds[1]);
    }, true],
    'an overbooked order, and the answer was lost' => [function (Order $order) {
        $order->tickets()->update(['status' => TicketStatus::Released]);
        $order->forceFill(['status' => OrderStatus::Overbooked])->save();
        $this->provider->refundFails = 'lost';
        rescue(fn () => app(Refunds::class)->cancel($order->fresh()), report: false);
        $this->travel(20)->minutes();
    }, 'refund_open', function () {
        $this->artisan('tickets:refunds')->assertSuccessful();
    }, false],
    'the second of two payments' => [function (Order $order) {
        $second = $order->payment()->replicate(['checkout_key'])->forceFill(['provider_id' => 'tr_second']);
        $second->save();
        event(new PaymentPaid($second));
        DB::table('payment_refund_requests')->insert(['payment_id' => $second->id, 'token' => (string) Str::uuid(),
            'reference' => 're_second', 'lines' => '[]', 'amount_cent' => 3000, 'created_at' => now()->subDay()]);
    }, 'refund_under_way', function () {
        DB::table('payment_refund_requests')->delete();
    }, true],
]);

it('calls a refund unclear only until the provider has said that it has it', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $status = fn () => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0.status');
    [$this->provider->refundFails, $this->provider->refundsLater] = ['lost', true];
    rescue(fn () => app(Refunds::class)->cancel($order, [$order->tickets[0]->id]), report: false);
    $this->travel(20)->minutes();
    expect($status())->toBe(__('tickets::cp.refund_open'));

    // It takes the provider a day or two, and nobody has to look at it any more.
    $this->artisan('tickets:refunds')->assertSuccessful();
    expect($status())->toBe(__('tickets::cp.refund_under_way'));

    $this->provider->settleRefund();
    $this->artisan('tickets:refunds')->assertSuccessful();
    expect($status())->toBe(OrderStatus::Paid->label())->and($order->validTickets()->count())->toBe(1);
});

it('names every order it is about to mark as done, and what each buyer still gets', function () {
    $this->signIn();
    $sale = $this->sale();
    $orders = collect(['browser-1', 'browser-2'])->map(function (string $browser) use ($sale) {
        $order = $this->paidOrder($sale, [1], $browser);
        app(Refunds::class)->cancel($order);
        app(PaymentRefunds::class)->releaseFailed($order->payment(), ['failed' => true] + last($this->provider->refunds));

        return $order;
    });

    $actions = $this->postJson(cp_route('tickets.orders.actions.bulk'), ['selections' => $orders->pluck('id')->all(), 'context' => []])->assertOk()->json();
    $question = collect($actions)->firstWhere('handle', 'tickets_settle')['confirmationText'];

    expect(substr_count($question, Money::display(1500, 'EUR')))->toBe(2)
        ->and($question)->toContain($orders[0]->number())->toContain($orders[1]->number());
});

it('asks the database no more often for a long list than for a short one', function () {
    $this->signIn();
    $sale = $this->sale();
    $count = function () use ($sale): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $refundThree = function (string $name) use ($sale): void {
        app(Refunds::class)->cancel($this->paidOrder($sale, [1], $name.'-refunded'));
        app(Chargebacks::class)->record($this->paidOrder($sale, [1], $name.'-charged-back')->payment(), 'chb_'.$name, 1500);
        $this->provider->refundsLater = true;
        app(Refunds::class)->cancel($this->paidOrder($sale, [1], $name.'-under-way'));
        $this->provider->refundsLater = false;
    };

    $refundThree('one');
    $short = $count();
    $refundThree('two');

    expect($count())->toBe($short);
});

it('refunds no other ticket when somebody comes in on the chosen one before the form is sent', function (int $quantity, array $chosen) {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [$quantity]);
    // The form is open, and at the door the evening has begun.
    app(Door::class)->scan($sale, $order->tickets[0]->code);

    $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_cancel', 'selections' => [$order->id], 'context' => [],
        'values' => ['tickets' => $order->tickets->only(array_map(fn (int $i) => $order->tickets[$i]->id, $chosen))->modelKeys()],
    ])->assertOk()->assertJsonPath('success', false)->assertJsonPath('message', $order->number().': '.__('tickets::cp.refund.changed'));

    expect($this->provider->refunds)->toBe([])
        ->and($order->tickets()->get()->every(fn (Ticket $ticket) => $ticket->admits()))->toBeTrue()
        ->and(__('tickets::cp.refund.changed'))->not->toContain('tickets::');
})->with(['one of two' => [2, [0]], 'one of three' => [3, [0]], 'two of three' => [3, [0, 1]], 'the only one' => [1, [0]]]);

it('hands out no code that is refused at the door', function (bool $isUsed, Closure $refund) {
    $this->signIn();
    $order = $this->paidOrder($this->sale(), [2]);
    [$good, $gone] = $order->tickets->all();
    $isUsed && app(Door::class)->admit($good) && app(Door::class)->admit($gone);
    $this->provider->refundsLater = true;
    $refund($order, $gone);
    Mail::fake();

    // One of the two, on the page and in the mail.
    expect(substr_count((string) $this->get($order->url())->assertOk()->getContent(), '<svg'))->toBe(1);
    $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_resend', 'selections' => [$order->id], 'context' => [],
        'values' => ['email' => 'gast@example.test', 'seen' => 'gast@example.test'],
    ])->assertOk()->assertJsonPath('message', trans_choice('tickets::cp.action.resent', 1));

    Mail::assertSent(TicketsMail::class, fn (TicketsMail $mail) => $mail->content()->with['tickets']->modelKeys() === [$good->id]);
})->with([
    'refunded on the ticket screen' => [false, fn ($order, $gone) => app(Refunds::class)->cancel($order, [$gone->id])],
    // Before the scheduler has seen it.
    'refunded on the payments screen just now' => [false, fn ($order) => refundOneOnThePaymentsScreen($order)],
    'used, and refunded on the payments screen' => [true, fn ($order) => refundOneOnThePaymentsScreen($order)],
]);

it('says so when there is nothing left to send', function () {
    $this->signIn();
    $order = $this->paidOrder($this->sale(), [1]);
    $mailedAt = $order->tickets[0]->mailed_at;
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);
    Mail::fake();

    $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_resend', 'selections' => [$order->id], 'context' => [],
        'values' => ['email' => 'gast@example.test', 'seen' => 'gast@example.test'],
    ])->assertOk()->assertJsonPath('success', false)->assertJsonPath('message', __('tickets::cp.action.resend_changed', ['orders' => $order->number()]));

    Mail::assertNothingSent();
    expect($order->tickets[0]->fresh()->mailed_at)->not->toBeNull()->toEqual($mailedAt)
        ->and(__('tickets::cp.action.resend_changed'))->not->toContain('tickets::');
});

it('says that a ticket was not sent when it is good again after the e-mail went out without it', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$sent, $left] = $order->tickets->all();
    $order->tickets()->update(['mailed_at' => null]);
    $isMissing = fn (): bool => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0.not_mailed');
    $isOffered = fn (): bool => app(ResendTickets::class)->visibleTo($order->fresh());

    // The first e-mail is still waiting when one of the two is on its way back.
    $this->provider->refundsLater = true;
    app(Refunds::class)->cancel($order->fresh(), [$left->id]);
    expect($isMissing())->toBeTrue();
    dispatch_sync(new SendTickets($order->id));
    expect($isMissing())->toBeFalse();

    $this->travel(1)->days();
    $this->provider->settleRefund(failed: true);
    $this->artisan('tickets:refunds');
    $this->artisan('tickets:release');
    expect($left->fresh()->isGood())->toBeTrue()->and($isMissing())->toBeTrue()->and($isOffered())->toBeTrue();

    dispatch_sync(new SendTickets($order->id));
    expect($isMissing())->toBeFalse();
});

it('does not ask for an e-mail that has nothing to send', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $order->tickets()->update(['mailed_at' => null]);
    $this->provider->refundsLater = true;
    app(Refunds::class)->cancel($order->fresh());

    expect($this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0.not_mailed'))->toBeFalse()
        ->and(app(ResendTickets::class)->visibleTo($order->fresh()))->toBeFalse();
});

it('sends the tickets again to a corrected address', function () {
    $this->signIn();
    $order = $this->paidOrder($this->sale(), [1]);
    Mail::fake();

    $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_resend', 'selections' => [$order->id], 'context' => [],
        'values' => ['email' => 'right@example.test', 'seen' => 'gast@example.test'],
    ])->assertOk();

    Mail::assertSent(TicketsMail::class, fn (TicketsMail $mail) => $mail->hasTo('right@example.test'));
    expect($order->fresh()->email)->toBe('right@example.test');
});

it('sends no ticket to an address that was corrected or erased while the form was open', function (Closure $change, ?string $email) {
    $this->signIn();
    $order = $this->paidOrder($this->sale(), [1]);
    $change($order);
    Mail::fake();

    $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_resend', 'selections' => [$order->id], 'context' => [],
        'values' => ['email' => 'gast@example.test', 'seen' => 'gast@example.test'],
    ])->assertOk()->assertJsonPath('success', false);

    Mail::assertNothingSent();
    expect($order->fresh()->email)->toBe($email);
})->with([
    'corrected' => [fn ($order) => $order->update(['email' => 'right@example.test']), 'right@example.test'],
    'erased' => [fn ($order) => Order::forget(Order::query()->whereKey($order->id)), null],
]);

it('says whose money stays when everybody is refunded', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->admit($order->tickets[0]);
    $sale->occurrence->cancel();

    $this->post(cp_route('tickets.refund', ['ticketSale' => $sale->id]))
        ->assertSessionHas('success', trans_choice('tickets::cp.refunds_started', 1).' '.trans_choice('tickets::cp.refunds_used', 1));

    expect($order->validTickets()->pluck('id')->all())->toBe([$order->tickets[0]->id])
        ->and(array_column($this->provider->refunds, 'amount'))->toBe([1500])
        ->and(__('tickets::cp.refunds_used'))->not->toContain('tickets::');
});

it('refunds everybody, but only when the date is called off', function () {
    $this->signIn();
    $sale = $this->sale();
    $this->paidOrder($sale, [2], 'browser-1');
    $this->paidOrder($sale, [1], 'browser-2');
    $refund = fn () => $this->post(cp_route('tickets.refund', ['ticketSale' => $sale->id]));

    $refund()->assertConflict();
    expect($this->provider->refunds)->toBe([]);

    $sale->occurrence->cancel();
    $refund()->assertRedirect();

    expect(array_column($this->provider->refunds, 'amount'))->toBe([3000, 1500])->and($sale->fresh()->taken)->toBe(0);

    // A second click finds nobody left.
    $refund()->assertRedirect();
    expect($this->provider->refunds)->toHaveCount(2);
});

it('says which orders have to wait when everybody is refunded', function (?string $refundFails) {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2], 'browser-1');
    $this->paidOrder($sale, [1], 'browser-2');
    $this->provider->refundsLater = true;
    $this->provider->refundFails = $refundFails;
    rescue(fn () => app(Refunds::class)->cancel($order, [$order->tickets[0]->id]), report: false);
    $this->provider->refundFails = null;
    $this->travel(20)->minutes();
    $sale->occurrence->cancel();
    $refund = fn () => $this->post(cp_route('tickets.refund', ['ticketSale' => $sale->id]));

    // Payments sends one refund after the other, so the second ticket has to wait.
    $refund()->assertSessionHas('success', trans_choice('tickets::cp.refunds_started', 1).' '.trans_choice('tickets::cp.refunds_waiting', 1));
    expect($this->provider->refunds)->toHaveCount(2)
        ->and(__('tickets::cp.refunds_waiting'))->not->toContain('tickets::');

    unset($this->provider->refunds[0]['pending']);
    app(PaymentRefunds::class)->fromProvider($order->payment(), $this->provider->refunds[0]);
    $refund()->assertSessionHas('success', trans_choice('tickets::cp.refunds_started', 1));
    expect($this->provider->refunds)->toHaveCount(3);
})->with(['the provider has it' => [null], 'its answer was lost' => ['lost']]);

it('counts what the bank has left for a used ticket as revenue', function (int $cent, string $revenue) {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->scan($sale, $order->tickets[0]->code);
    app(Chargebacks::class)->record($order->payment(), 'chb_1', $cent);

    $this->get(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()
        ->assertInertia(fn ($page) => $page->where('figures.3.value', Money::display((int) $revenue, 'EUR')));
})->with(['the other ticket' => [1500, '1500'], 'more than that' => [2000, '1000'], 'everything' => [3000, '0'], 'less, the rest is owed' => [500, '1500']]);

it('writes a guest list no spreadsheet will run', function () {
    $this->signIn();
    $sale = $this->sale();
    $this->paidOrder($sale, [1])->forceFill(['name' => '=HYPERLINK("x")'])->save();

    $csv = $this->get(cp_route('tickets.guests', ['ticketSale' => $sale->id]))->assertOk()->streamedContent();

    expect($csv)->toStartWith("\u{FEFF}")->toContain("'=HYPERLINK")->toContain('gast@example.test');
});

it('calls no ticket valid on paper that the door would refuse', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundsLater = true;
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);

    $csv = $this->get(cp_route('tickets.guests', ['ticketSale' => $sale->id]))->assertOk()->streamedContent();
    $row = fn (int $ticket) => (string) collect(explode("\n", $csv))->first(fn (string $row) => str_contains($row, $order->tickets[$ticket]->shortCode()));

    expect($row(0))->toContain(__('tickets::cp.refund_under_way'))->not->toContain(__('tickets::cp.ticket_status.valid'))
        ->and($row(1))->toContain(__('tickets::cp.ticket_status.valid'));
});

it('calls no ticket valid on paper when the date has been called off', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->admit($order->tickets[0]);
    $sale->occurrence->cancel();

    $csv = $this->get(cp_route('tickets.guests', ['ticketSale' => $sale->id]))->assertOk()->streamedContent();
    $row = fn (int $ticket) => (string) collect(explode("\n", $csv))->first(fn (string $row) => str_contains($row, $order->tickets[$ticket]->shortCode()));

    expect($row(0))->toContain(__('tickets::cp.ticket_status.valid'))
        ->and($row(1))->toContain(__('tickets::cp.date_off'))->not->toContain(__('tickets::cp.ticket_status.valid'))
        ->and(__('tickets::cp.date_off'))->not->toContain('tickets::');
});

it('calls no ticket valid on paper whose refund was started on the payments screen just now', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);

    expect($this->get(cp_route('tickets.guests', ['ticketSale' => $sale->id]))->assertOk()->streamedContent())
        ->toContain(__('tickets::cp.refund_under_way'))->not->toContain(__('tickets::cp.ticket_status.valid'));
});

it('does not mark a second debt as done that looks like the first', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $bookings = app(PaymentRefunds::class);

    foreach ($order->tickets as $i => $ticket) {
        app(Refunds::class)->cancel($order->fresh(), [$ticket->id]);
    }

    $bookings->releaseFailed($order->payment(), $this->provider->refunds[0]);
    $seen = $order->fresh()->state();
    $bookings->releaseFailed($order->payment(), $this->provider->refunds[1]);

    expect(app(Refunds::class)->done($order, $seen))->toBeFalse()
        ->and($order->fresh()->problem)->toBe('refund_came_back')
        ->and($order->tickets()->where('cancel_reason', 'refund_came_back')->count())->toBe(2)
        ->and(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeTrue()
        ->and($order->fresh()->problem)->toBeNull();
});

it('asks about the problem it has loaded, whatever turns up while it builds the question', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    $order->flag('not_told');
    // Loaded for the question. Then the buyer pays a second time.
    $shown = $order->fresh();
    $order->flag('paid_twice');

    expect(app(Refunds::class)->done($shown, $shown->state()))->toBeFalse()
        ->and($order->fresh()->problem)->toBe('paid_twice');
});

it('marks only the problem as done that was on the screen', function () {
    $this->signIn();
    $order = $this->paidOrder($this->sale(), [2]);
    $order->flag('not_told');
    $offer = fn () => collect($this->postJson(cp_route('tickets.orders.actions.bulk'), ['selections' => [$order->id], 'context' => []])->json())
        ->firstWhere('handle', 'tickets_settle');
    $confirm = fn (array $offer) => $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_settle', 'selections' => [$order->id], 'values' => $offer['values'], 'context' => [],
    ])->assertOk();
    $seen = $offer();
    expect($seen['confirmationText'])->toContain(__('tickets::cp.problem.not_told'));

    // While the question is on the screen, the bank takes a part back.
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1000);

    $confirm($seen)->assertJsonPath('success', false);
    expect($order->fresh()->problem)->toBe('rest_owed');

    $confirm($offer())->assertJsonPath('success', true);
    expect($order->fresh()->problem)->toBe('not_told');
});

it('asks for the right permission', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $show = cp_route('tickets.show', ['ticketSale' => $sale->id]);
    $cancel = fn () => $this->postJson(cp_route('tickets.orders.actions.run'), [
        'action' => 'tickets_cancel', 'selections' => [$order->id], 'values' => ['tickets' => [$order->tickets[0]->id]], 'context' => [],
    ]);

    $this->signIn([]);
    $this->getJson($show)->assertForbidden();

    $this->signIn(['view tickets']);
    $this->getJson($show)->assertOk();
    // Whoever has the door link can check in, so it is not for every reader.
    expect($this->get($show)->assertOk()->getContent())->not->toContain('tickets\/door')->not->toContain('tickets/door');
    $this->getJson(cp_route('tickets.create'))->assertForbidden();
    $this->getJson(cp_route('tickets.sellers.index'))->assertForbidden();
    $this->postJson(cp_route('tickets.refund', ['ticketSale' => $sale->id]))->assertForbidden();
    $cancel()->assertForbidden();

    $this->signIn(['view tickets', 'manage tickets']);
    $this->getJson(cp_route('tickets.create'))->assertOk();
    $cancel()->assertForbidden();

    expect($this->provider->refunds)->toBe([])->and($order->fresh()->status)->toBe(OrderStatus::Paid);
});

it('keeps the sales of two brands apart', function () {
    $mine = $this->sale();
    $brand = Brand::create(['handle' => 'other', 'name' => 'Other']);
    config()->set('brand-context.multi_brand', true);
    app('brand-context')->forget();
    $theirs = app('brand-context')->runFor($brand, fn () => $this->sale());
    $order = app('brand-context')->runFor($brand, fn () => $this->paidOrder($theirs, [1]));
    $this->signIn();

    expect($theirs->brand_id)->toBe($brand->id)->and($mine->brand_id)->not->toBe($brand->id);

    app('brand-context')->runFor($mine->brand_id, function () use ($mine, $theirs, $order) {
        expect(Sale::query()->pluck('id')->all())->toBe([$mine->id]);

        foreach (['show', 'edit', 'guests'] as $page) {
            $this->get(cp_route('tickets.'.$page, ['ticketSale' => $theirs->id]))->assertNotFound();
        }

        $this->post(cp_route('tickets.refund', ['ticketSale' => $theirs->id]))->assertNotFound();
        $this->postJson(cp_route('tickets.orders.actions.run'), [
            'action' => 'tickets_cancel', 'selections' => [$order->id], 'values' => [], 'context' => [],
        ])->assertNotFound();
        $this->get(cp_route('tickets.sellers.edit', ['ticketSeller' => $theirs->seller_id]))->assertNotFound();
        // The form does not offer the other brand's sellers, but it could be sent.
        $this->postJson(cp_route('tickets.store'), saleForm(['occurrence_id' => $this->date()->id, 'seller_id' => $theirs->seller_id]))
            ->assertUnprocessable()->assertJsonValidationErrors('seller_id');
    });

    expect($this->provider->refunds)->toBe([]);

    // The guest does not know about brands.
    $this->get($theirs->url())->assertOk();
    $this->get($order->url())->assertOk();
    $this->get($theirs->doorUrl())->assertOk();
});

it('keeps sellers who have sold something', function () {
    $this->signIn();
    $form = ['name' => 'Chor Nebenan', 'address' => 'Weg 1', 'email' => 'neben@example.test', 'phone' => null, 'tax_note' => null, 'uses_site_account' => false];

    $this->postJson(cp_route('tickets.sellers.store'), $form)->assertOk();
    $unused = Seller::query()->firstOrFail();
    expect($unused->gateway())->toBeNull();
    $this->get(cp_route('tickets.sellers.index'))->assertOk();
    $this->get(cp_route('tickets.sellers.edit', ['ticketSeller' => $unused->id]))->assertOk();
    $this->patchJson(cp_route('tickets.sellers.update', ['ticketSeller' => $unused->id]), ['uses_site_account' => true] + $form)->assertOk();
    expect($unused->fresh()->gateway())->not->toBeNull();

    $used = $this->sale()->seller;
    $this->delete(cp_route('tickets.sellers.destroy', ['ticketSeller' => $used->id]))->assertConflict();
    $this->delete(cp_route('tickets.sellers.destroy', ['ticketSeller' => $unused->id]))->assertRedirect();
    expect(Seller::query()->pluck('id')->all())->toBe([$used->id]);
});

it('replaces the door link and deletes only a sale without orders', function () {
    $this->signIn();
    $sale = $this->sale();
    $old = $sale->doorUrl();

    $this->post(cp_route('tickets.door', ['ticketSale' => $sale->id]))->assertRedirect();
    $this->get($old)->assertForbidden();

    $this->order($sale, [1]);
    $this->deleteJson(cp_route('tickets.destroy', ['ticketSale' => $sale->id]))->assertUnprocessable();

    $empty = $this->sale();
    $this->delete(cp_route('tickets.destroy', ['ticketSale' => $empty->id]))->assertRedirect();
    expect(Sale::query()->pluck('id')->all())->toBe([$sale->id])->and($empty->occurrence->fresh()->tickets_url)->toBeNull();
});

it('takes the seats taken and the tickets sold from one look at the database', function () {
    $this->signIn();
    $sale = $this->sale();

    // Somebody buys right after the sale has been read.
    $bought = false;
    DB::listen(function ($query) use ($sale, &$bought) {
        if (! $bought && str_starts_with($query->sql, 'select') && preg_match('/from .ticket_sales./', $query->sql)) {
            $bought = true;
            $this->paidOrder($sale, [1]);
        }
    });

    $figures = $this->get(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->inertiaProps('figures');

    expect($bought)->toBeTrue()->and($figures[1]['value'])->toBe(0);
});
