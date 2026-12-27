<?php

use Goldnead\Events\Enums\OccurrenceStatus;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Actions\ResendTickets;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Integrations\PersonalData;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Jobs\SendTickets;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Refunds;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Statamic\Facades\Antlers;
use Statamic\Facades\User;

it('tells everybody with a ticket when the date is called off', function () {
    Mail::fake();
    $sale = $this->sale();
    $paid = $this->paidOrder($sale, [1]);
    $this->order($sale, [1], 'browser-2');
    $open = $this->lastOrder();

    $sale->occurrence->cancel();

    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'called_off' && $mail->order->is($paid));

    // Nobody can pay for it any more, and nothing is refunded by itself.
    $this->travel(1)->minutes();
    $this->artisan('tickets:release');
    expect($open->fresh()->status)->toBe(OrderStatus::Released)->and($this->provider->refunds)->toBe([]);
});

it('asks for the money back that arrives after the date was called off', function (bool $isSwept) {
    $this->signIn();
    Mail::fake();
    $sale = $this->sale();
    $this->order($sale, [2]);
    $order = $this->lastOrder();
    $sale->occurrence->cancel();
    // Everybody else has been refunded by now, and nobody looks at the sale again.
    $this->post(cp_route('tickets.refund', ['ticketSale' => $sale->id]))->assertRedirect();
    if ($isSwept) {
        $this->provider->closes = false;
        $this->travel(26)->hours();
        $this->artisan('tickets:release');
    }
    expect($order->fresh()->status)->toBe($isSwept ? OrderStatus::Released : OrderStatus::Held);
    Mail::assertNothingSent();
    // A bank transfer can be on its way.
    $this->get($order->url())->assertOk()->assertSee('the money will be refunded')->assertDontSee('Nothing was charged');

    $this->providerSays(Payment::STATUS_PAID);

    expect($order->fresh()->status)->toBe(OrderStatus::Overbooked)
        ->and($order->validTickets()->count())->toBe(0)
        ->and($sale->fresh()->taken)->toBe(0)
        ->and($this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->json('data.0.status'))->toBe(__('tickets::cp.please_refund'));
    foreach (['paid_late' => 'gast@example.test', 'paid_late_seller' => 'chor@example.test'] as $kind => $to) {
        Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === $kind && $mail->hasTo($to)
            && str_contains($mail->content()->with['text'], Money::display(3000, 'EUR'))
            && ! str_contains($mail->content()->with['text'], 'seats'));
    }
    Mail::assertSent(Notice::class, 2);
    $this->get($order->url())->assertOk()->assertSee(__('tickets::public.status_off.overbooked'));

    $this->post(cp_route('tickets.refund', ['ticketSale' => $sale->id]))->assertRedirect();
    expect(array_column($this->provider->refunds, 'amount'))->toBe([3000])->and($order->fresh()->status)->toBe(OrderStatus::Refunded);
    $this->get($order->url())->assertOk()->assertSee(__('tickets::public.status_off.refunded'));
})->with(['still reserved' => false, 'not reserved any more' => true]);

it('tells somebody whose payment is noted in the moment the date is called off', function () {
    $sale = $this->sale();
    $this->order($sale, [1]);
    Mail::fake();
    // The other process looked for people to tell just before this order was one of them.
    Event::listen(JobProcessing::class, fn () => $sale->occurrence->newQuery()->update(['status' => OccurrenceStatus::Cancelled]));

    $this->providerSays(Payment::STATUS_PAID);

    expect($this->lastOrder()->status)->toBe(OrderStatus::Paid);
    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'called_off');
});

it('asks nobody to pay for a date that has been called off', function () {
    $sale = $this->sale();
    $payUrl = $this->order($sale, [1]);
    $order = $this->lastOrder();
    $this->get($order->url())->assertOk()->assertSee($payUrl);

    $sale->occurrence->cancel();
    $this->get($order->url())->assertOk()->assertSee(__('tickets::public.status_off.held'))
        ->assertDontSee($payUrl)->assertDontSee(__('tickets::public.pay'));

    $this->travel(1)->minutes();
    $this->artisan('tickets:release');
    expect($order->fresh()->status)->toBe(OrderStatus::Released);
    $this->get($order->url())->assertOk()->assertSee(__('tickets::public.status_off.released'))->assertDontSee(__('tickets::public.again'));
});

it('sends no entry codes for a date that has been called off', function () {
    $this->signIn();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $order->tickets()->update(['mailed_at' => null]);
    $isMissing = fn (): bool => $this->getJson(cp_route('tickets.show', ['ticketSale' => $sale->id]))->assertOk()->json('data.0.not_mailed');
    $isOffered = fn (): bool => app(ResendTickets::class)->visibleTo($order->fresh());
    expect($isMissing())->toBeTrue()->and($isOffered())->toBeTrue();
    $this->get($order->url())->assertOk()->assertSee('<svg', false)->assertSee(__('tickets::public.show_codes'));

    // The e-mail with the tickets is still waiting, and nobody has been refunded yet.
    $sale->occurrence->cancel();
    Mail::fake();
    dispatch_sync(new SendTickets($order->id));

    Mail::assertNothingSent();
    expect($isMissing())->toBeFalse()->and($isOffered())->toBeFalse();
    // Neither does the page of the order.
    $this->get($order->url())->assertOk()->assertSee(__('tickets::public.cancelled'))
        ->assertDontSee('<svg', false)->assertDontSee(__('tickets::public.show_codes'))->assertDontSee(__('tickets::public.print'));
});

it('promises a refund with the news only to somebody who is waiting for one', function (int $cent, ?Closure $meanwhile, bool $isPromised) {
    $sale = $this->sale([], [['name' => 'Normalpreis', 'price_cent' => $cent]]);
    $cent === 0 ? $this->order($sale, [2]) : $this->paidOrder($sale, [2]);
    $order = $this->lastOrder();
    $sale->occurrence->cancel();
    $meanwhile?->call($this, $order->fresh());
    Mail::fake();

    // The queue was late, or the mail server down.
    dispatch_sync(new SendNotice($order->id, 'called_off'));

    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, function (Notice $mail) use ($sale, $isPromised): bool {
        $text = $mail->content()->with['text'];

        return str_contains($text, 'will not take place') && ! str_contains($text, ':refund')
            && str_contains($text, __('tickets::mail.called_off.refund', ['seller' => $sale->seller->name])) === $isPromised;
    });
})->with([
    'paid' => [1500, null, true],
    'free' => [0, null, false],
    'one of two refunded' => [1500, fn (Order $order) => app(Refunds::class)->cancel($order, [$order->tickets[0]->id]), true],
    'all of it refunded' => [1500, fn (Order $order) => app(Refunds::class)->cancel($order), false],
    'taken back by the bank' => [1500, fn (Order $order) => app(Chargebacks::class)->record($order->payment(), 'chb_1'), false],
]);

it('calls no ticket good again after a failed refund when its date has been called off', function (bool $isCalledOff) {
    $order = $this->paidOrder($this->sale(), [1]);
    $isCalledOff && $order->sale->occurrence->cancel();
    Mail::fake();
    $this->provider->refundFails = 'rejected';
    rescue(fn () => app(Refunds::class)->cancel($order->fresh()), report: false);
    $order->fresh()->problem === 'refund_failed' || $this->fail('The refund went through.');
    dispatch_sync(new SendNotice($order->id, 'refund_failed_seller'));

    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'refund_failed_seller'
        && str_contains($mail->content()->with['text'], 'Please refund it once more')
        && str_contains($mail->content()->with['text'], 'is good for') !== $isCalledOff);
})->with(['called off' => true, 'takes place' => false]);

it('tells everybody when the date moves, with the old time and the new one', function () {
    Mail::fake();
    $sale = $this->sale();
    $this->paidOrder($sale, [1]);
    $before = $sale->when();

    $sale->occurrence->reschedule($sale->occurrence->starts_at->addWeek());

    Mail::assertSent(Notice::class, function (Notice $mail) use ($sale, $before) {
        $html = $mail->render();

        return $mail->kind === 'moved' && str_contains($html, $before) && str_contains($html, $sale->fresh()->when());
    });
});

it('announces no move to the time it has always been', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    [$first, $second] = [$sale->occurrence->starts_at, $sale->occurrence->starts_at->addWeek()];
    $sale->occurrence->reschedule($second);
    $sale->occurrence->reschedule($first);
    Mail::fake();

    // Both e-mails were still waiting.
    dispatch_sync(new SendNotice($order->id, 'moved', ['previous' => $first->toIso8601String()]));
    Mail::assertNotSent(Notice::class);

    dispatch_sync(new SendNotice($order->id, 'moved', ['previous' => $second->toIso8601String()]));
    Mail::assertSent(Notice::class, 1);
});

it('does not call tickets valid that are not any more when the e-mail about a new time goes out late', function (Closure $meanwhile) {
    $order = $this->paidOrder($this->sale(), [1]);
    $notice = new SendNotice($order->id, 'moved', ['previous' => now()->toIso8601String()]);
    Mail::fake();
    dispatch_sync(clone $notice);
    Mail::assertSent(Notice::class, 1);

    $meanwhile($order);
    Mail::fake();
    dispatch_sync(clone $notice);

    Mail::assertNotSent(Notice::class);
})->with([
    'called off' => [fn (Order $order) => $order->sale->occurrence->cancel()],
    'refunded' => [fn (Order $order) => app(Refunds::class)->cancel($order)],
]);

it('promises no entry at the new time with a ticket whose refund is under way', function (int $refunded, bool $onPaymentsScreen) {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundsLater = true;
    $onPaymentsScreen
        ? refundOneOnThePaymentsScreen($order, quantity: $refunded)
        : app(Refunds::class)->cancel($order, $order->tickets->take($refunded)->modelKeys());
    Mail::fake();

    $sale->occurrence->reschedule($sale->occurrence->starts_at->addDay());

    // The refund can still come to nothing, so the news goes out all the same.
    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'moved'
        && str_contains($mail->content()->with['text'], __('tickets::mail.moved.some_valid'))
        && ! str_contains($mail->content()->with['text'], __('tickets::mail.moved.valid')));
})->with(['one of two' => [1], 'all of them' => [2]])->with(['ticket screen' => [false], 'payments screen' => [true]]);

it('does not let a date go that somebody has ordered for', function () {
    $sale = $this->sale();
    $this->order($sale, [1]);

    expect(fn () => $sale->occurrence->delete())->toThrow(ValidationException::class)
        ->and(fn () => $sale->occurrence->event->delete())->toThrow(ValidationException::class)
        ->and(Sale::query()->count())->toBe(1);
});

it('lets a date go that nobody has ordered for', function () {
    $sale = $this->sale();

    $sale->occurrence->event->delete();

    expect(Sale::query()->count())->toBe(0);
});

it('forgets the guests of past dates and keeps the numbers', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);

    $this->travelTo($sale->occurrence->starts_at->addDays(89));
    $this->artisan('tickets:forget')->assertSuccessful();
    expect($order->fresh()->name)->toBe('Gerda Gast');

    $this->travel(2)->days();
    $this->artisan('tickets:forget')->assertSuccessful();
    expect($order->fresh()->only('name', 'email', 'buyer_key', 'total_cent'))
        ->toBe(['name' => null, 'email' => null, 'buyer_key' => null, 'total_cent' => 3000]);
    $this->get($order->url())->assertOk();
});

it('forgets nobody who is still waiting for the money of a date that was called off', function () {
    $sale = $this->sale();
    $waiting = $this->paidOrder($sale, [1]);
    $inside = $this->paidOrder($sale, [1], 'browser-2');
    app(Door::class)->admit($inside->tickets[0]);
    $refunded = $this->paidOrder($sale, [1], 'browser-3');
    app(Refunds::class)->cancel($refunded);
    $sale->occurrence->cancel();
    $this->travelTo($sale->occurrence->starts_at->addDays(200));

    $this->artisan('tickets:forget')->assertSuccessful();
    expect($waiting->fresh()->name)->toBe('Gerda Gast')
        ->and($inside->fresh()->name)->toBeNull()
        ->and($refunded->fresh()->name)->toBeNull();

    app(Refunds::class)->cancel($waiting->fresh());
    $this->artisan('tickets:forget')->assertSuccessful();
    expect($waiting->fresh()->name)->toBeNull();
});

it('answers with what became of the date and of the refund', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundsLater = true;
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
    $sale->occurrence->cancel();

    $answer = (new PersonalData)->collect(User::make()->email('gast@example.test'))['orders'][0];
    expect($answer['event_status'])->toBe('cancelled')
        ->and($answer['tickets'][0]['refund_requested_at'])->not->toBeNull()
        ->and($answer['tickets'][1]['refund_requested_at'])->toBeNull();
});

it('answers for one person and forgets one person', function () {
    $sale = $this->sale();
    $this->paidOrder($sale, [2]);
    $this->order($sale, [1], 'browser-2', 'other@example.test');
    $user = User::make()->email('Gast@Example.test');
    $data = new PersonalData;

    expect($data->available())->toBeTrue()
        ->and($data->collect($user)['orders'])->toHaveCount(1)
        ->and($data->collect($user)['orders'][0])->toMatchArray(['name' => 'Gerda Gast', 'event' => 'Winterkonzert', 'status' => 'paid'])
        ->and($data->erase($user)->anonymized)->toBe(['orders' => 1])
        ->and($data->collect($user)['orders'])->toBe([])
        ->and(Order::query()->whereNotNull('email')->pluck('email')->all())->toBe(['other@example.test'])
        ->and($sale->tickets()->where('status', 'valid')->count())->toBe(2);
});

it('shows a sale in a template', function () {
    $sale = $this->sale();
    $template = '{{ tickets :occurrence="id" }}{{ if no_results }}none{{ else }}{{ free }} {{ url }} {{ types }}[{{ name }} {{ price }}]{{ /types }}{{ /if }}{{ /tickets }}';
    $render = fn (string $id) => (string) Antlers::parse($template, ['id' => $id], true);

    expect($render($sale->occurrence->uuid))->toContain('100 '.$sale->url(), '[Normalpreis', '[Ermäßigt')
        ->and($render('nonsense'))->toBe('none');
});
