<?php

use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\Actions\CancelTickets;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

it('takes back one ticket of three', function () {
    Mail::fake();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2, 1]);
    $ticket = $order->tickets[2];

    expect(app(Refunds::class)->cancel($order, [$ticket->id]))->toBe(1)
        // 9.50 and not a third of the order.
        ->and(array_column($this->provider->refunds, 'amount'))->toBe([950])
        ->and($ticket->fresh()->status)->toBe(TicketStatus::Cancelled)
        ->and($ticket->fresh()->cancel_reason)->toBe('refunded')
        ->and($order->validTickets()->count())->toBe(2)
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($sale->fresh()->taken)->toBe(2)
        ->and($sale->types()->pluck('taken')->all())->toBe([2, 0])
        ->and(app(Door::class)->scan($sale, $ticket->code)['result'])->toBe('cancelled');
    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'refunded' && $mail->data['count'] === 1);
});

it('takes back the rest later, and nothing twice', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);

    expect(app(Refunds::class)->cancel($order->fresh()))->toBe(1)
        ->and(app(Refunds::class)->cancel($order->fresh()))->toBe(0)
        ->and(array_sum(array_column($this->provider->refunds, 'amount')))->toBe(3000)
        ->and($sale->fresh()->taken)->toBe(0);
});

it('keeps a ticket somebody has used', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->scan($sale, $order->tickets[0]->code);

    expect(app(Refunds::class)->cancel($order))->toBe(1)
        ->and(array_column($this->provider->refunds, 'amount'))->toBe([1500])
        ->and($order->tickets[0]->fresh()->status)->toBe(TicketStatus::Valid);
});

it('cancels a free ticket without a payment provider', function () {
    Mail::fake();
    $sale = $this->sale([], [['name' => 'Eintritt frei', 'price_cent' => 0]]);
    $this->order($sale, [2]);

    expect(app(Refunds::class)->cancel($this->lastOrder()))->toBe(2)
        ->and($this->provider->refunds)->toBe([])
        ->and($sale->fresh()->taken)->toBe(0);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'cancelled');
});

it('leaves the tickets valid when the provider says no', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundFails = 'rejected';

    expect(fn () => app(Refunds::class)->cancel($order))->toThrow(RefundFailed::class, __('tickets::cp.refund.refused'))
        ->and($sale->fresh()->taken)->toBe(2)
        ->and($order->validTickets()->whereNull('refund_requested_at')->count())->toBe(2)
        ->and(app(Door::class)->scan($sale, $order->tickets[0]->code)['result'])->toBe('ok');
});

it('closes the door while nobody knows whether the money went back', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundFails = 'timeout';

    expect(fn () => app(Refunds::class)->cancel($order))->toThrow(RefundFailed::class, __('tickets::cp.refund.unclear'))
        // The seats are not sold again before somebody has looked.
        ->and($sale->fresh()->taken)->toBe(2)
        ->and(app(Door::class)->scan($sale, $order->tickets[0]->code)['result'])->toBe('cancelled');
});

it('asks again when nobody ever got an answer', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundFails = 'timeout';
    rescue(fn () => app(Refunds::class)->cancel($order), report: false);

    $this->travel(16)->minutes();
    $this->artisan('tickets:release');
    // The money may be gone, so no clock makes the tickets good again.
    expect($order->validTickets()->whereNotNull('refund_requested_at')->count())->toBe(2);

    $this->provider->refundFails = null;
    expect(app(Refunds::class)->cancel($order->fresh()))->toBe(2)
        ->and($order->validTickets()->count())->toBe(0)
        ->and($sale->fresh()->taken)->toBe(0);
});

it('finds out what became of a refund nobody got an answer to', function (bool $arrived) {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundFails = 'timeout';
    rescue(fn () => app(Refunds::class)->cancel($order), report: false);

    if ($arrived) {
        $this->provider->refunds[] = ['id' => 're_1', 'amount' => 3000, 'target' => $order->payment()->provider_id,
            'token' => DB::table('payment_refund_requests')->value('token')];
    }

    // Too early, and then the provider cannot be asked: nothing is known.
    $this->artisan('tickets:refunds');
    $this->travel(1)->hours();
    $this->provider->isDown = true;
    $this->artisan('tickets:refunds');
    $this->artisan('tickets:release');
    expect($order->validTickets()->whereNotNull('refund_requested_at')->count())->toBe(2);

    $this->provider->isDown = false;
    $this->artisan('tickets:refunds');
    $this->artisan('tickets:release');

    expect($order->validTickets()->whereNull('refund_requested_at')->count())->toBe($arrived ? 0 : 2)
        ->and($sale->fresh()->taken)->toBe($arrived ? 0 : 2)
        ->and($order->fresh()->problem)->toBe($arrived ? null : 'refund_failed');
})->with(['it got there' => true, 'it did not' => false]);

it('closes the door for a refund from the payments screen as well', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    $this->provider->refundsLater = true;
    $requests = app(RefundRequests::class);
    $payment = $order->payment();
    $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $payment->items[0]->id, 'quantity' => 1]])['token']);

    $this->artisan('tickets:release');
    expect(app(Door::class)->scan($sale, $second->code)['result'])->toBe('cancelled')
        ->and(app(Door::class)->scan($sale, $first->code)['result'])->toBe('ok');

    $this->travel(1)->days();
    $this->provider->settleRefund();
    $this->artisan('tickets:refunds');
    expect($order->validTickets()->pluck('id')->all())->toBe([$first->id]);
});

it('leaves the tickets valid when the provider cannot be reached', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundFails = 'down';

    expect(fn () => app(Refunds::class)->cancel($order))->toThrow(RefundFailed::class)
        ->and($order->validTickets()->whereNull('refund_requested_at')->count())->toBe(2)
        ->and($order->fresh()->problem)->toBe('refund_failed');
});

it('waits with the seat until the money is on its way', function () {
    Mail::fake();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    $this->provider->refundsLater = true;

    expect(app(Refunds::class)->cancel($order, [$first->id]))->toBe(1)
        ->and($first->fresh()->status)->toBe(TicketStatus::Valid)
        ->and(app(Door::class)->scan($sale, $first->code)['result'])->toBe('cancelled')
        ->and($sale->fresh()->taken)->toBe(2);
    Mail::assertNotSent(Notice::class);

    // One at a time. The second ticket must not get stuck behind the first.
    expect(fn () => app(Refunds::class)->cancel($order->fresh(), [$second->id]))
        ->toThrow(RefundFailed::class, __('tickets::cp.refund.under_way'))
        ->and($second->fresh()->refund_requested_at)->toBeNull();

    // However long it takes.
    $this->travel(3)->days();
    $this->artisan('tickets:release');
    $this->artisan('tickets:refunds');
    expect($first->fresh()->refund_requested_at)->not->toBeNull();

    // The provider's notice never comes, so the answer is fetched.
    $this->provider->settleRefund();
    $this->artisan('tickets:refunds');

    expect($first->fresh()->status)->toBe(TicketStatus::Cancelled)
        ->and($second->fresh()->admits())->toBeTrue()
        ->and($sale->fresh()->taken)->toBe(1)
        ->and(app(Refunds::class)->cancel($order->fresh()))->toBe(1);
    Mail::assertSent(Notice::class, 1);
});

it('makes the tickets good again when the refund comes to nothing', function () {
    Mail::fake();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    $this->provider->refundsLater = true;
    app(Refunds::class)->cancel($order);

    $this->travel(1)->days();
    $this->provider->settleRefund(failed: true);
    $this->artisan('tickets:refunds');
    $this->artisan('tickets:release');

    expect(app(Door::class)->scan($sale, $order->tickets[0]->code)['result'])->toBe('ok')
        ->and($order->fresh()->problem)->toBe('refund_failed');
    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'refund_failed_seller' && $mail->hasTo('chor@example.test'));

    // Works the second time. The other ticket was to be refunded as well, and
    // now somebody is inside on it: a person decides.
    $this->provider->refundsLater = false;
    expect(app(Refunds::class)->cancel($order->fresh()))->toBe(1)
        ->and($order->fresh()->problem)->toBe('refund_failed')
        ->and(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeTrue()
        ->and($order->fresh()->problem)->toBeNull();
});

it('says so when money that was sent comes back', function () {
    Mail::fake();
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Refunds::class)->cancel($order);

    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    // The seats may belong to somebody else by now.
    expect($order->validTickets()->count())->toBe(0)
        ->and($sale->fresh()->taken)->toBe(0)
        ->and($order->fresh()->problem)->toBe('refund_came_back');
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->kind === 'refund_came_back_seller');
});

it('keeps tickets and money together after one refund came back', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [3]);
    [$back, $next, $last] = $order->tickets->all();
    app(Refunds::class)->cancel($order, [$back->id]);
    $this->provider->settleRefund(failed: true);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    // Another ticket is refunded. It goes, and the first one is still owed.
    app(Refunds::class)->cancel($order->fresh(), [$next->id]);
    expect($order->validTickets()->pluck('id')->all())->toBe([$last->id])
        ->and($order->fresh()->problem)->toBe('refund_came_back')
        ->and($sale->fresh()->taken)->toBe(1);

    // The first one is paid out again, from the payments screen. Nobody else loses a ticket.
    $requests = app(RefundRequests::class);
    $payment = $order->payment();
    $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $payment->items[0]->id, 'quantity' => 1]])['token']);
    expect($order->validTickets()->pluck('id')->all())->toBe([$last->id])
        ->and($order->fresh()->problem)->toBeNull()
        ->and($sale->fresh()->taken)->toBe(1);
});

it('counts right after somebody has paid a refund that came back by hand', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [3]);
    [$back, $next, $last] = $order->tickets->all();
    app(Refunds::class)->cancel($order, [$back->id]);
    $this->provider->settleRefund(failed: true);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    app(Refunds::class)->done($order, $order->fresh()->state());
    expect($order->fresh()->problem)->toBeNull();

    // The next refund is for another ticket.
    $requests = app(RefundRequests::class);
    $payment = $order->payment();
    $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $payment->items[0]->id, 'quantity' => 1]])['token']);
    expect($order->validTickets()->pluck('id')->all())->toBe([$next->id])->and($sale->fresh()->taken)->toBe(1);
});

it('waits with "done" until the refund that pays the debt is through', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    [$back, $other] = $order->tickets->all();
    app(Refunds::class)->cancel($order, [$back->id]);
    $this->provider->settleRefund(failed: true);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    // The seller sends it once more, and thinks that this is it.
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);
    expect(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeFalse();

    app(PaymentRefunds::class)->fromProvider($order->payment(), $this->provider->refunds[1]);

    // Paid with it was the first ticket, and nobody lost another one.
    expect($order->validTickets()->pluck('id')->all())->toBe([$other->id])->and($order->fresh()->problem)->toBeNull();
});

it('asks the seller for nothing that was done while the e-mail was waiting', function (string $kind, Closure $given, Closure $meanwhile, ?int $owed) {
    $order = $this->paidOrder($this->sale(), [2]);
    $given->call($this, $order);
    $send = fn () => dispatch_sync(new SendNotice($order->id, $kind, ['tickets' => 'Normalpreis']));
    Mail::fake();
    $send();
    Mail::assertSent(Notice::class, 1);

    // The queue was late, or the mail server down.
    $meanwhile->call($this, $order->fresh());
    Mail::fake();
    $send();

    Mail::assertSent(Notice::class, $owed === null ? 0 : 1);
    $owed === null || Mail::assertSent(Notice::class, fn (Notice $mail) => str_contains($mail->content()->with['text'], Money::display($owed, 'EUR')));
})->with(function (): array {
    $overbooked = function (Order $order): void {
        $order->tickets()->update(['status' => TicketStatus::Released]);
        $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    };
    $cameBack = function (Order $order): void {
        app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
        app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    };
    $done = fn (Order $order) => app(Refunds::class)->done($order, $order->state());

    return [
        'overbooked, a part is back' => ['overbooked_seller', $overbooked, fn (Order $order) => refundOneOnThePaymentsScreen($order), 1500],
        'overbooked, all of it is back' => ['overbooked_seller', $overbooked, fn (Order $order) => app(Refunds::class)->cancel($order), null],
        'overbooked, and it is on its way' => ['overbooked_seller', $overbooked, function (Order $order): void {
            $this->provider->refundsLater = true;
            app(Refunds::class)->cancel($order);
        }, null],
        'a refund came back, and was paid by hand' => ['refund_came_back_seller', $cameBack, $done, null],
        'a refund failed, and somebody has seen to it' => ['refund_failed_seller', fn (Order $order) => $order->flag('refund_failed'), $done, null],
    ];
});

it('remembers a refund that failed until that ticket is refunded, whatever becomes of the others', function () {
    $order = $this->paidOrder($this->sale(), [3]);
    [$failed, $other, $third] = $order->tickets->all();
    $send = fn () => dispatch_sync(new SendNotice($order->id, 'refund_failed_seller'));
    $fail = function (Ticket ...$tickets) use ($order): void {
        $this->provider->refundsLater = true;
        app(Refunds::class)->cancel($order->fresh(), array_map(fn (Ticket $ticket) => $ticket->id, $tickets));
        $this->travel(1)->days();
        $this->provider->settleRefund(failed: true);
        $this->artisan('tickets:refunds');
        $this->artisan('tickets:release');
        $this->provider->refundsLater = false;
    };
    $fail($failed, $third);
    $seen = $order->fresh()->state();

    // The e-mail is still waiting when another refund goes through, and that of one of the two.
    app(Refunds::class)->cancel($order->fresh(), [$other->id]);
    expect($order->fresh()->problem)->toBe('refund_failed');
    app(Refunds::class)->cancel($order->fresh(), [$third->id]);
    expect($order->fresh()->problem)->toBe('refund_failed');
    Mail::fake();
    $send();

    Mail::assertSent(Notice::class, function (Notice $mail) use ($failed, $other, $third): bool {
        $text = $mail->content()->with['text'];

        return str_contains($text, $failed->shortCode()) && ! str_contains($text, $third->shortCode()) && ! str_contains($text, $other->shortCode());
    });

    app(Refunds::class)->cancel($order->fresh(), [$failed->id]);
    Mail::fake();
    $send();

    expect($order->fresh()->problem)->toBeNull();
    Mail::assertNotSent(Notice::class);
});

it('asks for no second try of a refund while that one is under way', function (bool $onPaymentsScreen) {
    $order = $this->paidOrder($this->sale(), [2]);
    [$again, $waiting] = $order->tickets->all();
    $this->provider->refundFails = 'rejected';
    rescue(fn () => app(Refunds::class)->cancel($order, $onPaymentsScreen ? [$again->id] : null), report: false);
    $this->provider->refundFails = null;
    $this->provider->refundsLater = true;
    $onPaymentsScreen ? refundOneOnThePaymentsScreen($order) : app(Refunds::class)->cancel($order, [$again->id]);
    $send = fn () => dispatch_sync(new SendNotice($order->id, 'refund_failed_seller'));

    Mail::fake();
    $send();
    // The other one still needs somebody, when it was to go as well.
    Mail::assertSent(Notice::class, $onPaymentsScreen ? 0 : 1);
    $onPaymentsScreen || Mail::assertSent(Notice::class, fn (Notice $mail) => str_contains($mail->content()->with['text'], $waiting->shortCode())
        && ! str_contains($mail->content()->with['text'], $again->shortCode()));
    expect($order->fresh()->problem)->toBe('refund_failed');

    // That one comes to nothing as well, and then the seller hears of it.
    Mail::fake();
    $this->travel(1)->days();
    $this->provider->settleRefund(failed: true);
    $this->artisan('tickets:refunds');
    $this->artisan('tickets:release');
    Mail::assertSent(Notice::class, fn (Notice $mail) => str_contains($mail->content()->with['text'], $again->shortCode()));
})->with(['ticket screen' => [false], 'payments screen' => [true]]);

it('sends no money that somebody has paid by hand since the order was loaded', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    app(Refunds::class)->cancel($order->fresh());
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    // One of many in a refund for all of them, and its turn comes late.
    $loaded = $order->fresh();
    app(Refunds::class)->done($order, $order->fresh()->state());

    expect(app(Refunds::class)->cancel($loaded))->toBe(0)
        ->and($this->provider->refunds)->toHaveCount(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::Refunded);
});

it('lets nobody pay by hand while the provider is being asked for the same money', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    app(Refunds::class)->cancel($order->fresh());
    $this->provider->settleRefund(failed: true);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    // Its list of refunds is being read. Payments has nothing on record yet.
    $isDone = null;
    $this->provider->meanwhile = function () use ($order, &$isDone): void {
        $isDone = app(Refunds::class)->done($order, $order->fresh()->state());
    };
    app(Refunds::class)->cancel($order->fresh());

    expect($isDone)->toBeFalse()
        ->and($this->provider->refunds)->toHaveCount(2)
        ->and($order->fresh()->settled_cent)->toBe(0)
        ->and($order->fresh()->status)->toBe(OrderStatus::Refunded);
});

it('promises the buyer no money that has come back in the meantime', function (bool $isFromVersion020) {
    $order = $this->paidOrder($this->sale(), [1]);
    Bus::fake([SendNotice::class]);
    app(Refunds::class)->cancel($order);
    $notice = Bus::dispatched(SendNotice::class)->sole();
    // It did not say which refund it was about.
    ! $isFromVersion020 || $notice->data = ['count' => 1];
    $kinds = function () use ($notice): array {
        Mail::fake();
        app()->call([$notice, 'handle']);

        return Mail::sent(Notice::class)->map(fn (Notice $mail) => $mail->kind)->all();
    };
    expect($kinds())->toBe(['refunded']);

    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    // The ticket is gone all the same.
    expect($kinds())->toBe(['cancelled']);
})->with(['queued by this version' => false, 'queued before the update' => true]);

it('tells the seller which tickets stay cancelled when a refund comes back', function (bool $isGoodwill) {
    $order = $this->paidOrder($this->sale(), [2]);
    [$gone, $good] = $order->tickets->all();
    $isGoodwill
        ? app(PaymentRefunds::class)->record($order->payment(), 500, 're_dashboard')
        : app(Refunds::class)->cancel($order, [$gone->id]);
    Mail::fake();
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $isGoodwill ? ['id' => 're_dashboard', 'amount' => 500] : $this->provider->refunds[0]);

    Mail::assertSent(Notice::class, function (Notice $mail) use ($isGoodwill, $gone, $good): bool {
        $text = $mail->content()->with['text'];

        return $mail->kind === 'refund_came_back_seller'
            && ! str_contains($text, $good->shortCode())
            && str_contains($text, $gone->shortCode()) === ! $isGoodwill
            && str_contains($text, 'cancelled') === ! $isGoodwill;
    });
})->with(['of one ticket' => [false], 'of no ticket' => [true]]);

it('writes to the seller at the address they have now', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    $order->flag('refund_came_back');
    $notice = new SendNotice($order->id, 'refund_came_back_seller');
    $order->sale->seller->update(['email' => 'new@example.test']);
    Mail::fake();

    dispatch_sync($notice);

    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->hasTo('new@example.test'));
});

it('remembers the free ticket as well that could not be cancelled along with the others', function () {
    $sale = $this->sale([], [['name' => 'Normalpreis', 'price_cent' => 1500], ['name' => 'Kind', 'price_cent' => 0]]);
    $order = $this->paidOrder($sale, [1, 1]);
    [$paid, $free] = $order->tickets->all();
    $this->provider->refundFails = 'rejected';
    rescue(fn () => app(Refunds::class)->cancel($order), report: false);
    $this->provider->refundFails = null;

    // All the money is back, and the child can still come in.
    app(Refunds::class)->cancel($order->fresh(), [$paid->id]);
    expect($free->fresh()->admits())->toBeTrue()->and($order->fresh()->problem)->toBe('refund_failed');

    app(Refunds::class)->cancel($order->fresh(), [$free->id]);
    expect($free->fresh()->admits())->toBeFalse()->and($order->fresh()->problem)->toBeNull();
});

it('does not take a refund as seen to that failed after somebody looked', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $this->provider->refundFails = 'rejected';
    rescue(fn () => app(Refunds::class)->cancel($order, [$order->tickets[0]->id]), report: false);
    $seen = $order->fresh()->state();
    rescue(fn () => app(Refunds::class)->cancel($order, [$order->tickets[1]->id]), report: false);

    expect(app(Refunds::class)->done($order, $seen))->toBeFalse()
        ->and(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeTrue()
        ->and($order->fresh()->problem)->toBeNull();
});

it('takes the ticket whose refund failed first on the payments screen, until somebody has seen to it', function (bool $isDone) {
    $order = $this->paidOrder($this->sale(), [2]);
    [$failed, $newest] = $order->tickets->all();
    $this->provider->refundFails = 'rejected';
    rescue(fn () => app(Refunds::class)->cancel($order, [$failed->id]), report: false);
    $this->provider->refundFails = null;
    expect($order->fresh()->problem)->toBe('refund_failed');
    ! $isDone || app(Refunds::class)->done($order, $order->fresh()->state());

    refundOneOnThePaymentsScreen($order);

    expect($order->fresh()->problem)->toBeNull()
        ->and($order->validTickets()->pluck('id')->all())->toBe([$isDone ? $failed->id : $newest->id]);
})->with(['not yet' => [false], 'seen to' => [true]]);

it('takes no amount as paid that was not on the screen', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
    $this->provider->settleRefund(failed: true);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);
    // The question is on the screen while the second try is under way, so it names no amount.
    $amount = Money::display(1500, 'EUR');
    $seen = $order->fresh()->state();
    expect(app(Refunds::class)->problem($order->fresh()))->not->toContain($amount);

    // That one comes to nothing as well, and only then somebody says yes.
    app(PaymentRefunds::class)->releaseFailed($order->payment(), ['failed' => true] + $this->provider->refunds[1]);

    expect(app(Refunds::class)->done($order, $seen))->toBeFalse()
        ->and(app(Refunds::class)->problem($order->fresh()))->toContain($amount)
        ->and(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeTrue();
});

it('names no amount when only a person can know it', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
    // For the bad seat of the one who stays, or a part of the money for the one who does not? The provider does not say.
    app(PaymentRefunds::class)->record($order->payment(), 500, 're_dashboard');
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);

    expect(app(Refunds::class)->problem($order->fresh()))->toBe(__('tickets::cp.problem.refund_came_back'));
});

it('is done with an overbooked order whose refund came back and was paid by hand', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    app(Refunds::class)->cancel($order->fresh());
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    expect($order->fresh()->status)->toBe(OrderStatus::Overbooked)->and($order->fresh()->problem)->toBe('refund_came_back');

    app(Refunds::class)->done($order, $order->fresh()->state());

    // Nobody is offered to send the money again.
    expect($order->fresh()->status)->toBe(OrderStatus::Refunded)
        ->and(app(CancelTickets::class)->visibleTo($order->fresh()))->toBeFalse();

    // Somebody sends it all the same, and that one comes back. The buyer still has the first.
    app(PaymentRefunds::class)->record($order->payment(), 3000, 're_dashboard');
    app(PaymentRefunds::class)->releaseFailed($order->payment(), ['id' => 're_dashboard', 'amount' => 3000]);
    expect($order->fresh()->status)->toBe(OrderStatus::Refunded)->and($order->fresh()->problem)->toBeNull();
});

it('names what the buyer of an overbooked order still gets, and is done with all of it', function (bool $isSentAgain, int $owed) {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    refundOneOnThePaymentsScreen($order);
    $this->provider->settleRefund(failed: true);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    $isSentAgain && refundOneOnThePaymentsScreen($order);

    // Not only what came back. The other 15 € have never been sent, and nobody would ask for them any more.
    expect(app(Refunds::class)->problem($order->fresh()))->toContain(Money::display($owed, 'EUR'))
        ->and($order->fresh()->status)->toBe(OrderStatus::Overbooked);

    app(Refunds::class)->done($order, $order->fresh()->state());

    expect($order->fresh()->status)->toBe(OrderStatus::Refunded)
        ->and($order->fresh()->settled_cent)->toBe($owed)->and(app(Refunds::class)->problem($order->fresh()))->toBeNull();
})->with(['a part came back' => [false, 3000], 'and was sent once more' => [true, 1500]]);

it('remembers a goodwill refund that came back until somebody has dealt with it', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $bookings = app(PaymentRefunds::class);
    $bookings->record($order->payment(), 500, 're_one');
    $bookings->record($order->payment(), 300, 're_two');
    $bookings->releaseFailed($order->payment(), ['id' => 're_one', 'amount' => 500]);
    expect($order->fresh()->problem)->toBe('refund_came_back')->and($order->validTickets()->count())->toBe(2);

    $bookings->record($order->payment(), 200, 're_three');
    expect($order->fresh()->problem)->toBe('refund_came_back');
});

it('does not hide a double payment behind other problems', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->flag('paid_twice');
    $this->provider->refundFails = 'rejected';
    rescue(fn () => app(Refunds::class)->cancel($order), report: false);
    expect($order->fresh()->problem)->toBe('paid_twice');

    $this->provider->refundFails = null;
    app(Refunds::class)->cancel($order->fresh());
    expect($order->fresh()->problem)->toBe('paid_twice');

    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    expect($order->fresh()->problem)->toBe('paid_twice');

    // The one problem is dealt with, so the other one comes up.
    app(Refunds::class)->done($order, $order->fresh()->state());
    expect($order->fresh()->problem)->toBe('refund_came_back');
});

it('cancels the free ticket that was chosen, and no other', function (bool $later) {
    Mail::fake();
    $sale = $this->sale([], [['name' => 'Normalpreis', 'price_cent' => 1500], ['name' => 'Kind', 'price_cent' => 0]]);
    $order = $this->paidOrder($sale, [1, 2]);
    [$paid, $child, $other] = $order->tickets->all();
    $this->provider->refundsLater = $later;

    // All the money of this order, but not all of its tickets.
    expect(app(Refunds::class)->cancel($order, [$paid->id, $child->id]))->toBe(2);

    if ($later) {
        app(PaymentRefunds::class)->fromProvider($order->payment(), $this->provider->refunds[0]);
    }

    expect($order->validTickets()->pluck('id')->all())->toBe([$other->id])->and($sale->fresh()->taken)->toBe(1);
    Mail::assertSent(Notice::class, 1);
    Mail::assertSent(Notice::class, fn (Notice $mail) => $mail->data['count'] === 2);
})->with(['at once' => false, 'a day later' => true]);

it('keeps the tickets when the second of two payments is refunded', function () {
    $sale = $this->sale();
    $this->order($sale, [1]);
    $first = $this->provider->lastId();
    $order = $this->lastOrder();
    // Another payment, for the same order.
    $this->order($sale, [1], 'browser-2');
    $second = $this->provider->lastId();
    Payment::query()->where('provider_id', $second)->firstOrFail()->forceFill(['meta' => ['ticket_order' => $order->uuid]])->save();

    $this->providerSays(Payment::STATUS_PAID, $first);
    $this->providerSays(Payment::STATUS_PAID, $second);
    expect($order->fresh()->problem)->toBe('paid_twice')->and($order->validTickets()->count())->toBe(1);

    app(PaymentRefunds::class)->record(Payment::query()->where('provider_id', $second)->firstOrFail(), 1500, 're_second');

    expect($order->validTickets()->count())->toBe(1)->and($order->fresh()->problem)->toBeNull();
});

it('hands out nothing for money that has gone back already', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $payment = Payment::query()->firstOrFail();
    // Paid, but handing out failed, and somebody refunded it in the meantime.
    $payment->forceFill(['status' => Payment::STATUS_PAID, 'paid_at' => now()])->save();
    app(PaymentRefunds::class)->record($payment, 3000, 're_early');

    event(new PaymentPaid($payment->fresh()));

    expect($this->lastOrder()->validTickets()->count())->toBe(0)->and($sale->fresh()->taken)->toBe(0);
});

it('marks an order whose buyer could not be told', function () {
    $sale = $this->sale([], [['name' => 'Eintritt frei', 'price_cent' => 0]]);
    $this->order($sale, [1]);
    // No sender address. The mailer answers false and throws nothing.
    $this->mock(BrandMailer::class)->shouldReceive('send')->andReturn(false);

    app(Refunds::class)->cancel($this->lastOrder());
    expect($this->lastOrder()->problem)->toBe('not_told');

    // A missing e-mail never hides a problem with money.
    $this->lastOrder()->forceFill(['problem' => 'refund_failed'])->save();
    (new SendNotice($this->lastOrder()->id, 'cancelled'))->failed();
    expect($this->lastOrder()->problem)->toBe('refund_failed');
});

it('gives the money of an overbooked order back', function () {
    $sale = $this->sale(['capacity' => 2]);
    $this->order($sale, [2], 'late');
    $late = $this->provider->lastId();
    $order = $this->lastOrder();
    $this->provider->closes = false;
    $this->travel(26)->hours();
    $this->artisan('tickets:release');
    $this->paidOrder($sale, [2], 'quick');
    $this->providerSays(Payment::STATUS_PAID, $late);

    app(Refunds::class)->cancel($order->fresh());

    expect(array_column($this->provider->refunds, 'amount'))->toBe([3000])
        ->and($order->fresh()->status)->toBe(OrderStatus::Refunded)
        // The seats belong to whoever was quicker.
        ->and($sale->fresh()->taken)->toBe(2);
    $this->get($order->url())->assertOk()->assertSee(__('tickets::public.status.refunded'));

    // The provider reports the old payment once more.
    $this->providerSays(Payment::STATUS_PAID, $late);
    expect($order->fresh()->status)->toBe(OrderStatus::Refunded);
});

it('is done with an overbooked order when the bank has taken all of the money back', function (int $cent) {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();

    app(Chargebacks::class)->record($order->payment(), 'chb_1', $cent);

    expect($order->fresh()->status)->toBe(OrderStatus::Refunded)->and($order->fresh()->problem)->toBeNull();
})->with(['all of it' => 3000, 'it does not say how much' => 0]);

it('asks for the rest of an overbooked order when the bank has taken a part, until the buyer has it', function (bool $isByHand) {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();

    app(Chargebacks::class)->record($order->payment(), 'chb_1', 500);
    expect($order->fresh()->status)->toBe(OrderStatus::Overbooked)->and($order->fresh()->problem)->toBe('rest_owed');

    $isByHand
        ? app(Refunds::class)->done($order, $order->fresh()->state())
        : app(PaymentRefunds::class)->record($order->payment(), 2500, 're_dashboard');
    $this->artisan('tickets:release');

    expect($order->fresh()->status)->toBe(OrderStatus::Refunded)
        ->and($order->fresh()->problem)->toBeNull()->and($order->fresh()->settled_cent)->toBe($isByHand ? 2500 : 0);
})->with(['by hand' => true, 'in the dashboard of the provider' => false]);

it('keeps a refund with its ticket when a wrong tap is taken back before the scheduler has seen it', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$unused, $inside] = $order->tickets->all();
    app(Door::class)->admit($inside);
    $this->provider->refundsLater = true;
    // Nobody pays back a ticket somebody is inside on while there is another one.
    refundOneOnThePaymentsScreen($order);

    app(Door::class)->undo($inside->fresh());

    expect(app(Door::class)->scan($sale, $unused->code)['result'])->toBe('cancelled')
        ->and(app(Door::class)->scan($sale, $inside->code)['result'])->toBe('ok');
});

it('follows a full refund from the payments screen', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);

    app(PaymentRefunds::class)->record($order->payment(), 3000, 're_elsewhere');

    expect($order->validTickets()->count())->toBe(0)->and($sale->fresh()->taken)->toBe(0);
});

it('leaves the tickets valid after a goodwill refund', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);

    app(PaymentRefunds::class)->record($order->payment(), 500, 're_goodwill');

    expect($order->validTickets()->count())->toBe(2)->and($sale->fresh()->taken)->toBe(2);
});

it('cancels everything when the bank takes the money back', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);

    app(Chargebacks::class)->record($order->payment(), 'chb_1', 3000);

    expect($order->validTickets()->count())->toBe(0)
        ->and($order->tickets()->pluck('cancel_reason')->unique()->all())->toBe(['chargeback'])
        ->and($sale->fresh()->taken)->toBe(0);
});
