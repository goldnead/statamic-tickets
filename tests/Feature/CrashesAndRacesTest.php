<?php

use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Mail\TicketsMail;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/*
| Two things at the same moment, or a server that breaks off halfway. What can
| be played through in one process is here; the rest is in tests/Concurrency.
*/

/** Does it right after the next thing that is written to the database. */
function rightAfterTheNextCommit(Closure $do): void
{
    $isFirst = true;

    Event::listen(TransactionCommitted::class, function () use (&$isFirst, $do): void {
        if ($isFirst) {
            $isFirst = false;
            $do();
        }
    });
}

/** The process ends as soon as the next change to a ticket is written for good. */
function breakOffAfterTheTickets(): void
{
    $level = DB::transactionLevel();
    $isWritten = $isOver = false;
    $breakOff = function () use ($level, &$isWritten, &$isOver): void {
        if ($isWritten && ! $isOver && DB::transactionLevel() === $level) {
            $isOver = true;

            throw new RuntimeException('Killed.');
        }
    };

    Event::listen(TransactionCommitted::class, $breakOff);
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$isWritten, $breakOff): void {
        $isWritten = $isWritten || preg_match('/^update .event_tickets/', $query->sql) === 1;
        $breakOff();
    });
}

/** Payments has noted the money, and the process ended before anybody was told. */
function breakOffAfterThePayment(Order $order): void
{
    $order->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now()]);
}

/**
 * Payments has noted what the bank took, and nobody was told.
 *
 * When a listener throws, payments takes `charged_back_at` off again until the
 * provider repeats itself. The money is gone all the same.
 */
function breakOffAfterTheChargeback(Order $order, bool $aListenerThrew, int $cent = 1500): void
{
    DB::table('payment_chargebacks')->insert(['payment_id' => $order->payment_id, 'reference' => 'chb_1', 'amount_cent' => $cent, 'created_at' => now()]);
    $order->payment()->update(['charged_back_at' => $aListenerThrew ? null : now()]);
}

/** The ways money goes back without a word to us. */
dataset('money goes back, nobody told', [
    'chargeback' => [fn (Order $order) => breakOffAfterTheChargeback($order, false)],
    'chargeback, and a listener threw' => [fn (Order $order) => breakOffAfterTheChargeback($order, true)],
    'refund in the dashboard of the provider' => [fn (Order $order) => $order->payment()->update(['refunded_cent' => 1500, 'refunded_at' => now()])],
]);

it('hands the tickets out when the money for a released order came and the server broke off', function (int $capacity, OrderStatus $expected) {
    $sale = $this->sale(['capacity' => $capacity]);
    $this->order($sale, [2], 'late');
    $late = $this->lastOrder();
    $this->provider->closes = false;
    $this->travel(26)->hours();
    $this->artisan('tickets:release');
    expect($late->fresh()->status)->toBe(OrderStatus::Released);
    $this->paidOrder($sale, [2], 'quick');

    breakOffAfterThePayment($late);
    $this->artisan('tickets:release')->assertSuccessful();

    expect($late->fresh()->status)->toBe($expected)
        ->and($sale->fresh()->taken)->toBe($capacity);
})->with(['there is room' => [4, OrderStatus::Paid], 'there is none' => [2, OrderStatus::Overbooked]]);

it('does not hand out what was refunded while the server was away', function () {
    Mail::fake();
    $sale = $this->sale();
    $this->order($sale, [2]);
    $order = $this->lastOrder();
    breakOffAfterThePayment($order);
    refundOneOnThePaymentsScreen($order);

    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->validTickets()->count())->toBe(1)
        ->and($sale->fresh()->taken)->toBe(1);
    Mail::assertSent(TicketsMail::class, 1);
});

it('hands out nothing when the bank was faster than the tickets', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $order = $this->lastOrder();
    // Payments has claimed the payment and is about to tell us.
    rightAfterTheNextCommit(fn () => app(Chargebacks::class)->record($order->payment(), 'chb_1', 3000));

    $this->providerSays(Payment::STATUS_PAID);

    expect($order->payment()->fulfilled_at)->not->toBeNull()
        ->and($order->validTickets()->count())->toBe(0)
        ->and($sale->fresh()->taken)->toBe(0)
        ->and($order->fresh()->problem)->toBeNull();
});

it('says so when the bank takes back a part and the tickets are gone', function (bool $weKnow, bool $paymentsKnows) {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $order = $this->lastOrder();

    if ($weKnow) {
        $this->providerSays(Payment::STATUS_PAID);
    } elseif ($paymentsKnows) {
        breakOffAfterThePayment($order);
    }

    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1000);
    $this->artisan('tickets:release')->assertSuccessful();

    // 20 € are still with the seller, and nobody has a ticket for them.
    expect($order->validTickets()->count())->toBe(0)
        ->and($sale->fresh()->taken)->toBe(0)
        ->and($order->fresh()->problem)->toBe('rest_owed')
        ->and(__('tickets::cp.problem.rest_owed'))->not->toContain('tickets::');

    app(Chargebacks::class)->record($order->payment(), 'chb_2', 2000);
    expect($order->fresh()->problem)->toBeNull();
})->with([
    'a paid order' => [true, true],
    'the server broke off after the payment' => [false, true],
    'the notice of the payment never came' => [false, false],
]);

it('owes nothing when the bank leaves the money for the ticket that was used', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->scan($sale, $order->tickets[0]->code);

    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1500);

    expect($order->validTickets()->pluck('id')->all())->toBe([$order->tickets[0]->id])
        ->and($order->fresh()->problem)->toBe('used_and_refunded');
});

it('lets nobody in whose money is gone when the server broke off before it told us', function (Closure $goBack, bool $atTheDoor) {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $goBack($order);

    if ($atTheDoor) {
        expect(app(Door::class)->scan($sale, $order->tickets[0]->code)['result'])->toBe('cancelled');
    } else {
        $this->artisan('tickets:release')->assertSuccessful();
    }

    expect($order->validTickets()->count())->toBe(0)->and($sale->fresh()->taken)->toBe(0);
})->with('money goes back, nobody told')->with(['at the door' => true, 'a minute later' => false]);

it('sends no money after the bank has taken it', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    breakOffAfterTheChargeback($order, true);

    expect(fn () => app(Refunds::class)->cancel($order))->toThrow(RefundFailed::class)
        ->and($this->provider->refunds)->toBe([]);
});

it('says what is owed once it is known, and not while a refund is under way', function (int $tickets, bool $arrives, ?string $problem) {
    $order = $this->paidOrder($this->sale(), [$tickets]);
    $this->provider->refundsLater = true;
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);

    // One ticket is being refunded, and the bank takes the money for another one.
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1500);
    $this->artisan('tickets:release')->assertSuccessful();
    expect($order->fresh()->problem)->toBeNull();

    unset($this->provider->refunds[0]['pending']);
    $arrives || $this->provider->refunds[0]['failed'] = true;
    $this->travel(61)->minutes();
    $this->artisan('tickets:refunds')->assertSuccessful();
    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBe($problem);
})->with([
    'it arrives, and that was all' => [2, true, null],
    'it comes to nothing' => [2, false, 'rest_owed'],
    'it arrives, and there is more' => [3, true, 'rest_owed'],
    'it comes to nothing, and there is more' => [3, false, 'rest_owed'],
]);

it('closes the door for the ticket that is being refunded, not for the one that was refused', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1, 1]);
    [$adult, $reduced] = $order->tickets->all();
    $this->provider->refundsLater = true;
    rightAfterTheNextCommit(fn () => refundOneOnThePaymentsScreen($order, 950));

    expect(fn () => app(Refunds::class)->cancel($order, [$adult->id]))->toThrow(RefundFailed::class, __('tickets::cp.refund.under_way'))
        ->and($adult->fresh()->admits())->toBeTrue()
        ->and($reduced->fresh()->admits())->toBeFalse()
        ->and($order->fresh()->problem)->toBeNull();
});

it('closes the door for a second kind of ticket while the first one is marked', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1, 1]);
    [$adult, $reduced] = $order->tickets->all();
    $this->provider->refundsLater = true;
    // The other refund is in, and this one has not been told yet that it is late.
    $adult->forceFill(['refund_requested_at' => now()])->save();
    refundOneOnThePaymentsScreen($order, 950);

    expect(app(Door::class)->scan($sale, $reduced->code)['result'])->toBe('cancelled');
});

it('opens the door again for a ticket whose refund never got out, while another one is under way', function (array $quantities, Closure $refund) {
    Mail::fake();
    $order = $this->paidOrder($this->sale(), $quantities);
    [$lost, $other] = $order->tickets->all();
    $this->provider->refundFails = 'timeout';
    rescue(fn () => app(Refunds::class)->cancel($order, [$lost->id]), report: false);
    $this->provider->refundFails = null;
    $this->provider->refundsLater = true;
    $this->travel(16)->minutes();

    $refund($order->fresh(), $other);
    $this->artisan('tickets:release')->assertSuccessful();

    expect($lost->fresh()->admits())->toBeTrue()
        ->and($other->fresh()->admits())->toBeFalse()
        ->and($order->fresh()->problem)->toBe('refund_failed');
    // The seller hears which one it was.
    Mail::assertSent(Notice::class, function (Notice $mail) use ($lost, $other): bool {
        return $mail->kind === 'refund_failed_seller'
            && str_contains($mail->render(), $lost->shortCode()) && ! str_contains($mail->render(), $other->shortCode());
    });

    // However long that takes, it is about the other one.
    $this->travel(1)->days();
    $this->artisan('tickets:release')->assertSuccessful();
    $this->provider->settleRefund();
    $this->artisan('tickets:refunds')->assertSuccessful();

    expect($order->validTickets()->pluck('id')->all())->toBe([$lost->id])->and($lost->fresh()->admits())->toBeTrue();
})->with([
    'the same kind' => [[2], fn (Order $order, Ticket $other) => app(Refunds::class)->cancel($order, [$other->id])],
    'another kind' => [[1, 1], fn (Order $order, Ticket $other) => app(Refunds::class)->cancel($order, [$other->id])],
    'on the payments screen' => [[1, 1], fn (Order $order, Ticket $other) => refundOneOnThePaymentsScreen($order, $other->price_cent)],
]);

it('lets a free ticket go with the one it was chosen with, whether the scheduler has run or not', function (bool $hasRun) {
    $order = $this->paidOrder($this->sale([], [['name' => 'Normalpreis', 'price_cent' => 1500], ['name' => 'Kind', 'price_cent' => 0]]), [2, 1]);
    [$first, , $free] = $order->tickets->all();
    // The server breaks off between the marks and the refund, and somebody refunds both on the other screen.
    $order->tickets()->whereKey([$first->id, $free->id])->update(['refund_requested_at' => Order::now()]);
    $this->travel(5)->minutes();
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order, quantity: 2);

    foreach ($hasRun ? [1, 20] : [] as $minutes) {
        $this->travel($minutes)->minutes();
        $this->artisan('tickets:release')->assertSuccessful();
    }

    $this->provider->settleRefund();
    app(PaymentRefunds::class)->fromProvider($order->payment(), $this->provider->refunds[0]);

    expect($order->validTickets()->count())->toBe(0)->and($order->fresh()->problem)->toBeNull();
})->with([false, true]);

it('does not cancel another ticket for a refund that was lost and found', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    $this->provider->refundFails = 'timeout';
    rescue(fn () => app(Refunds::class)->cancel($order, [$first->id]), report: false);
    // It got there. Only the answer was lost.
    $this->provider->refunds[] = ['id' => 're_1', 'amount' => 1500, 'target' => $order->payment()->provider_id, 'pending' => true,
        'token' => DB::table('payment_refund_requests')->value('token')];
    $this->provider->refundFails = null;
    $this->travel(16)->minutes();

    expect(fn () => app(Refunds::class)->cancel($order->fresh(), [$second->id]))->toThrow(RefundFailed::class)
        ->and($first->fresh()->admits())->toBeFalse()
        ->and($second->fresh()->admits())->toBeTrue();

    $this->provider->settleRefund();
    $this->artisan('tickets:refunds');
    expect($order->validTickets()->pluck('id')->all())->toBe([$second->id])
        ->and(array_column($this->provider->refunds, 'amount'))->toBe([1500]);
});

it('sends the money for one ticket once when two people refund at the same moment', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    // The ticket is marked. Before its money is asked for, somebody else is quicker.
    rightAfterTheNextCommit(fn () => refundOneOnThePaymentsScreen($order));

    expect(app(Refunds::class)->cancel($order, [$first->id]))->toBe(1)
        ->and(array_column($this->provider->refunds, 'amount'))->toBe([1500])
        ->and($first->fresh()->status)->toBe(TicketStatus::Cancelled)
        ->and($second->fresh()->admits())->toBeTrue()
        ->and($order->fresh()->problem)->toBeNull()
        ->and($sale->fresh()->taken)->toBe(1);
});

it('closes the door in the moment a refund is asked for on the payments screen', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);

    // No scheduler in between.
    expect(app(Door::class)->scan($sale, $order->tickets[0]->code)['result'])->toBe('cancelled');
});

it('does not sell the seat of somebody who is sitting on it', function (Closure $moneyGoesBack) {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $ticket = $order->tickets[0];
    app(Door::class)->scan($sale, $ticket->code);

    $moneyGoesBack($order);

    expect($ticket->fresh()->status)->toBe(TicketStatus::Valid)
        ->and($sale->fresh()->taken)->toBe(1)
        // A person has to know: the money is back, and the guest is inside.
        ->and($order->fresh()->problem)->toBe('used_and_refunded')
        ->and(__('tickets::cp.problem.used_and_refunded'))->not->toContain('tickets::');

    // Somebody has dealt with it. It does not come up again by itself.
    app(Refunds::class)->done($order, $order->fresh()->state());
    app(Door::class)->scan($sale, $ticket->code);
    event(new PaymentPaid($order->payment()));
    $this->travel(20)->minutes();
    $this->artisan('tickets:release')->assertSuccessful();
    expect($order->fresh()->problem)->toBeNull();

    // It was a wrong tap. Nobody is inside, and nobody gets in on it any more.
    app(Door::class)->undo($ticket->fresh());

    expect($ticket->fresh()->status)->toBe(TicketStatus::Cancelled)
        ->and($order->tickets()->whereNotNull('checked_in_at')->count())->toBe(0)
        ->and($sale->fresh()->taken)->toBe(0)
        ->and(app(Door::class)->scan($sale, $ticket->code)['result'])->toBe('cancelled');
})->with([
    'refund' => [refundOneOnThePaymentsScreen(...)],
    'chargeback' => [fn (Order $order) => app(Chargebacks::class)->record($order->payment(), 'chb_1', 1500)],
]);

it('leaves a used ticket alone while its money is on the way, and when it comes back', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $ticket = $order->tickets[0];
    app(Door::class)->scan($sale, $ticket->code);
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);

    $this->artisan('tickets:release');
    expect(app(Door::class)->scan($sale, $ticket->code)['result'])->toBe('used');

    $this->travel(1)->days();
    $this->provider->settleRefund();
    $this->artisan('tickets:refunds');
    $this->artisan('tickets:release');
    expect($order->fresh()->problem)->toBe('used_and_refunded');

    // The seller has the money again and the guest was there: nothing is owed.
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    app(Refunds::class)->done($order, $order->fresh()->state());
    expect($order->fresh()->problem)->toBeNull()
        ->and($ticket->fresh()->cancel_reason)->toBeNull()
        ->and($sale->fresh()->taken)->toBe(1);
});

it('says so when the refund of a used ticket comes to nothing, and forgets nobody before', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $ticket = $order->tickets[0];
    app(Door::class)->scan($sale, $ticket->code);
    $this->provider->refundsLater = true;
    refundOneOnThePaymentsScreen($order);
    $this->travelTo($sale->occurrence->starts_at->addDays(200));

    $this->artisan('tickets:forget')->assertSuccessful();
    expect($order->fresh()->name)->not->toBeNull();

    $this->artisan('tickets:release')->assertSuccessful();
    // The wrong tap can still be taken back.
    expect(app(Door::class)->search($sale, 'Gerda')[0]['admits'])->toBeTrue();

    $this->provider->settleRefund(failed: true);
    $this->artisan('tickets:refunds')->assertSuccessful();
    $this->travel(20)->minutes();
    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBe('refund_failed')->and($ticket->fresh()->admits())->toBeTrue();
});

it('still says that a refund failed when the server breaks off over it', function (bool $isLater) {
    // Sending catches everything, and this must get through.
    Bus::fake([SendNotice::class]);
    $order = $this->paidOrder($this->sale(), [1]);

    if ($isLater) {
        $this->provider->refundsLater = true;
        app(Refunds::class)->cancel($order);
        $this->provider->settleRefund(failed: true);
        $this->travel(20)->minutes();
        $this->artisan('tickets:refunds')->assertSuccessful();
        breakOffAfterTheTickets();
        $refund = fn () => app(Refunds::class)->reopen();
    } else {
        $this->provider->refundFails = 'rejected';
        $this->provider->meanwhile = breakOffAfterTheTickets(...);
        $refund = fn () => app(Refunds::class)->cancel($order);
    }

    expect($refund)->toThrow(RuntimeException::class, 'Killed.');
    $this->travel(20)->minutes();
    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBe('refund_failed')->and($order->tickets[0]->fresh()->admits())->toBeTrue();
})->with(['said at once' => [false], 'said days later' => [true]]);

it('keeps a lost refund with the ticket it was for, whenever the notice comes', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    [$this->provider->refundFails, $this->provider->refundsLater] = ['lost', true];
    rescue(fn () => app(Refunds::class)->cancel($order, [$first->id]), report: false);
    $this->provider->refundFails = null;
    $this->travel(16)->minutes();

    // Somebody asks for the other ticket. While that is with the provider, its notice about the first one arrives.
    $this->provider->meanwhile = function () use ($order): void {
        $this->provider->settleRefund();
        app(PaymentRefunds::class)->fromProvider($order->payment(), $this->provider->refunds[0]);
    };
    rescue(fn () => app(Refunds::class)->cancel($order->fresh(), [$second->id]), report: false);

    expect($first->fresh()->status)->toBe(TicketStatus::Cancelled);
    $this->travel(16)->minutes();
    $this->artisan('tickets:release');
    expect($first->fresh()->admits())->toBeFalse()
        // The second one is closed exactly if there is a refund for it as well.
        ->and($second->fresh()->admits())->toBe(count($this->provider->refunds) === 1);
});

it('says what is owed when a wrong tap is taken back after the bank took a part', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->scan($sale, $order->tickets[0]->code);
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1500);

    app(Door::class)->undo($order->tickets[0]->fresh());

    expect($order->validTickets()->count())->toBe(0)
        ->and($order->fresh()->problem)->toBe('rest_owed');
});

it('does not count a used ticket that was refunded as paid for', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$paid, $refunded] = $order->tickets->each(fn (Ticket $ticket) => app(Door::class)->scan($sale, $ticket->code))->all();
    refundOneOnThePaymentsScreen($order);
    expect($refunded->fresh()->cancel_reason)->toBe('refunded');
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1000);

    app(Door::class)->undo($paid->fresh());

    // 5 € are left, and the guest who is inside has had their money back.
    expect($order->fresh()->problem)->toBe('rest_owed');
});

it('says so when the server broke off and the ticket had been used', function (Closure $goBack) {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    app(Door::class)->scan($sale, $order->tickets[0]->code);
    $goBack($order);

    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBe('used_and_refunded')
        ->and($order->validTickets()->count())->toBe(1);
})->with('money goes back, nobody told');

it('gives the money that came back to the ticket it was sent for', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$refunded, $used] = $order->tickets->all();
    app(Refunds::class)->cancel($order, [$refunded->id]);
    app(Door::class)->scan($sale, $used->code);
    refundOneOnThePaymentsScreen($order);
    expect($order->fresh()->problem)->toBe('used_and_refunded');

    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[1]);

    // The guest was there and the seller has the money: as if nothing had happened.
    expect($refunded->fresh()->cancel_reason)->toBe('refunded')
        ->and($used->fresh()->cancel_reason)->toBeNull()
        ->and($order->fresh()->problem)->toBeNull();

    app(Door::class)->undo($used->fresh());
    expect($used->fresh()->admits())->toBeTrue();
});

/** Version 0.2.0 did not write down which refund a ticket went with. The update finds out. */
function updateFromVersion020(Order $order): void
{
    $order->tickets()->update(['refund_id' => null]);
    (require __DIR__.'/../../database/migrations/2026_12_26_000002_tell_which_refund_old_tickets_went_with.php')->up();
}

it('knows after the update which refund a ticket went with', function () {
    $order = $this->paidOrder($this->sale(), [3, 1]);
    [$first, $second, $third, $other] = $order->tickets->all();
    app(Refunds::class)->cancel($order, [$first->id]);
    app(Refunds::class)->cancel($order->fresh(), [$other->id]);
    $before = $order->tickets()->pluck('refund_id', 'id')->all();

    updateFromVersion020($order);
    expect($order->tickets()->pluck('refund_id', 'id')->all())->toBe($before);

    // The first one comes back, and then the second ticket is refunded: not mixed up.
    $this->provider->refunds[0]['failed'] = true;
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    app(Refunds::class)->cancel($order->fresh(), [$second->id]);

    expect($order->validTickets()->pluck('id')->all())->toBe([$third->id])
        ->and($first->fresh()->cancel_reason)->toBe('refund_came_back')
        ->and($order->fresh()->problem)->toBe('refund_came_back');
});

it('still knows after the update that a refund had failed, whichever ticket it was for', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $fine = $this->paidOrder($this->sale(), [1], 'browser-2');
    // All that 0.2.0 wrote down. The e-mail is still waiting.
    $order->flag('refund_failed');
    updateFromVersion020($order);

    Mail::fake();
    dispatch_sync(new SendNotice($order->id, 'refund_failed_seller'));
    Mail::assertSent(Notice::class, 1);

    // Nobody knows whether this was the one, so a person has to say so.
    app(Refunds::class)->cancel($order->fresh(), [$order->tickets[0]->id]);
    expect($order->fresh()->problem)->toBe('refund_failed')
        ->and(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeTrue()
        ->and($order->fresh()->problem)->toBeNull()
        ->and($fine->tickets[0]->fresh()->refund_failed)->toBeFalse();
});

it('knows after the update which tickets were sent, and after going back whether all of them were', function () {
    [$sent, $not] = [$this->paidOrder($this->sale(), [2]), $this->paidOrder($this->sale(), [2], 'browser-2')];
    $sentAt = fn (Order $order) => $order->tickets()->toBase()->pluck('mailed_at')->map(fn (?string $at) => $at === null ? null : substr($at, 0, 19))->all();
    DB::table('event_tickets')->update(['mailed_at' => null]);
    DB::table('ticket_orders')->where('id', $sent->id)->update(['mailed_at' => '2026-12-25 10:00:00']);
    $migration = require __DIR__.'/../../database/migrations/2026_12_26_000002_tell_which_refund_old_tickets_went_with.php';

    $migration->up();
    expect($sentAt($sent))->toBe(['2026-12-25 10:00:00', '2026-12-25 10:00:00'])->and($sentAt($not))->toBe([null, null]);

    // One of the two went out, and one that was not sent is cancelled.
    $not->tickets[0]->forceFill(['mailed_at' => now()])->save();
    $sent->tickets[1]->forceFill(['mailed_at' => null, 'status' => TicketStatus::Cancelled])->save();
    $migration->down();
    expect(DB::table('ticket_orders')->where('id', $sent->id)->value('mailed_at'))->toStartWith('2026-12-25 10:00:00')
        ->and(DB::table('ticket_orders')->where('id', $not->id)->value('mailed_at'))->toBeNull();
});

it('goes on where an update broke off', function () {
    $order = $this->paidOrder($this->sale(), [3]);
    [$first, $second] = $order->tickets->all();
    app(Refunds::class)->cancel($order, [$first->id]);
    $this->travel(1)->minutes();
    app(Refunds::class)->cancel($order->fresh(), [$second->id]);
    $before = $order->tickets()->pluck('refund_id', 'id')->all();
    // MySQL keeps what a migration has written when it breaks off.
    updateFromVersion020($order);
    $second->fresh()->forceFill(['refund_id' => null])->save();

    (require __DIR__.'/../../database/migrations/2026_12_26_000002_tell_which_refund_old_tickets_went_with.php')->up();

    expect($order->tickets()->pluck('refund_id', 'id')->all())->toBe($before);
});

it('says so when the bank takes a part of a second payment before anybody heard of it', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    $second = $order->payment()->replicate(['checkout_key'])->forceFill(['provider_id' => 'tr_second']);
    $second->save();

    app(Chargebacks::class)->record($second, 'chb_1', 500);
    expect($order->fresh()->problem)->toBe('paid_twice');

    app(Chargebacks::class)->record($second->fresh(), 'chb_2', 1000);
    expect($order->fresh()->problem)->toBeNull();
});

it('asks nobody to pay back a second payment the bank has taken without saying how much', function (bool $isKnown) {
    $order = $this->paidOrder($this->sale(), [1]);
    $second = $order->payment()->replicate(['checkout_key'])->forceFill(['provider_id' => 'tr_second']);
    $second->save();
    $isKnown && event(new PaymentPaid($second));
    expect($order->fresh()->problem)->toBe($isKnown ? 'paid_twice' : null);

    app(Chargebacks::class)->record($second, 'chb_1');
    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBeNull()->and($order->validTickets()->count())->toBe(1);
})->with(['after the order was marked' => true, 'before anybody heard of it' => false]);

it('finds a second payment nobody told us about, and says so once', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    $second = $order->payment()->replicate(['checkout_key'])->forceFill(['provider_id' => 'tr_second']);
    $second->save();

    $this->artisan('tickets:release')->assertSuccessful();
    expect($order->fresh()->problem)->toBe('paid_twice')->and($order->validTickets()->count())->toBe(1);

    // Paid back by hand. The provider repeats itself, and the scheduler runs on.
    app(Refunds::class)->done($order, $order->fresh()->state());
    event(new PaymentPaid($second));
    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBeNull();
});

it('asks nobody to pay what the bank has taken already', function (int $cent, ?string $problem) {
    $order = $this->paidOrder($this->sale(), [2]);
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    expect($order->fresh()->problem)->toBe('refund_came_back');

    app(Chargebacks::class)->record($order->payment(), 'chb_1', $cent);

    // One debt, one mark.
    expect($order->fresh()->getRawOriginal('problem'))->toBe($problem);
})->with(['everything' => [3000, null], 'a part' => [1000, 'rest_owed']]);

it('knows after the update which refund took everything that was left', function () {
    $order = $this->paidOrder($this->sale(), [3]);
    // One ticket, then in the dashboard of the provider 5 € for a bad seat, and the rest.
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);
    $this->travel(1)->minutes();
    app(PaymentRefunds::class)->record($order->payment(), 500, 're_seat');
    app(PaymentRefunds::class)->record($order->payment(), 2500, 're_rest');
    $before = $order->tickets()->pluck('refund_id', 'id')->all();
    expect($before)->not->toContain(null)->and(array_unique($before))->toHaveCount(2);

    updateFromVersion020($order);

    expect($order->tickets()->pluck('refund_id', 'id')->all())->toBe($before);
});

it('says so when the refund of the second of two payments comes back', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    // Another payment, for the same order.
    $this->order($sale, [1], 'browser-2');
    $second = $this->lastOrder()->payment();
    $this->lastOrder()->update(['payment_id' => null]);
    $second->forceFill(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now(), 'meta' => ['ticket_order' => $order->uuid]])->save();
    event(new PaymentPaid($second));
    expect($order->fresh()->problem)->toBe('paid_twice');

    app(PaymentRefunds::class)->record($second, 1500, 're_second');
    expect($order->fresh()->problem)->toBeNull();

    app(PaymentRefunds::class)->releaseFailed($second->fresh(), ['id' => 're_second', 'amount' => 1500]);
    expect($order->fresh()->problem)->toBe('paid_twice')->and($order->validTickets()->count())->toBe(1);

    // Another try is on its way. If that comes to nothing, only the mark says so.
    DB::table('payment_refund_requests')->insert(['payment_id' => $second->id, 'token' => (string) Str::uuid(),
        'lines' => '[]', 'amount_cent' => 1500, 'created_at' => now()->subMinutes(20)]);
    expect(app(Refunds::class)->done($order->fresh(), $order->fresh()->state()))->toBeFalse()
        ->and($order->fresh()->problem)->toBe('paid_twice');

    // It never got there, and nobody has to find that out by hand.
    $this->artisan('tickets:refunds')->assertSuccessful();
    expect(DB::table('payment_refund_requests')->count())->toBe(0);

    app(Chargebacks::class)->record($second->fresh(), 'chb_1', 1500);
    expect($order->fresh()->problem)->toBeNull()->and($order->validTickets()->count())->toBe(1);
});

it('owes nothing any more when the bank takes the rest and the server breaks off', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1000);
    expect($order->fresh()->problem)->toBe('rest_owed');

    DB::table('payment_chargebacks')->insert(['payment_id' => $order->payment_id, 'reference' => 'chb_2', 'amount_cent' => 2000, 'created_at' => now()]);
    $this->artisan('tickets:release')->assertSuccessful();

    expect($order->fresh()->problem)->toBeNull();
});

it('knows how much was paid by hand when an earlier refund comes back', function () {
    $order = $this->paidOrder($this->sale(), [3]);
    app(Refunds::class)->cancel($order, [$order->tickets[0]->id]);

    // The bank takes one ticket, and the seller pays the last one by hand.
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 1500);
    expect($order->fresh()->problem)->toBe('rest_owed')
        ->and(app(Refunds::class)->done($order, $order->fresh()->state()))->toBeTrue()
        ->and($order->fresh()->problem)->toBeNull();
    $this->artisan('tickets:release')->assertSuccessful();
    expect($order->fresh()->problem)->toBeNull();

    // The first ticket is owed again. Nobody has paid that one.
    app(PaymentRefunds::class)->releaseFailed($order->payment(), $this->provider->refunds[0]);
    expect($order->fresh()->problem)->toBe('rest_owed');
});

it('forgets no problem because of a worse one', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    app(Door::class)->scan($sale, $order->tickets[0]->code);
    app(Door::class)->scan($sale, $order->tickets[1]->code);
    $order->flag('refund_failed');

    refundOneOnThePaymentsScreen($order);

    expect($order->fresh()->problem)->toBe('used_and_refunded');
});

it('lets nobody in from the moment the refund is asked for', function (bool $fromTicketScreen) {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $atTheDoor = null;
    $scan = function () use ($sale, $order, &$atTheDoor): void {
        $atTheDoor = app(Door::class)->scan($sale, $order->tickets[0]->code)['result'];
    };
    // First its list is read. Then the provider has the request and has not answered.
    $this->provider->meanwhile = function () use ($scan): void {
        $this->provider->meanwhile = $scan;
    };

    $fromTicketScreen ? app(Refunds::class)->cancel($order) : refundOneOnThePaymentsScreen($order);

    expect($atTheDoor)->toBe('cancelled')
        ->and($order->validTickets()->count())->toBe(0);
})->with(['from the ticket screen' => true, 'from the payments screen' => false]);

it('gives back the rest of an overbooked order after a part of it', function () {
    $order = $this->paidOrder($this->sale(), [2]);
    $order->tickets()->update(['status' => TicketStatus::Released]);
    $order->forceFill(['status' => OrderStatus::Overbooked])->save();
    refundOneOnThePaymentsScreen($order);
    expect($order->fresh()->status)->toBe(OrderStatus::Overbooked);

    app(Refunds::class)->cancel($order->fresh());

    expect(array_column($this->provider->refunds, 'amount'))->toBe([1500, 1500])
        ->and($order->fresh()->status)->toBe(OrderStatus::Refunded);
});

it('does not call a refund failed because the mail about it could not be sent', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    config(['mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'nonsense']]);

    expect(app(Refunds::class)->cancel($order))->toBe(2)
        ->and(array_column($this->provider->refunds, 'amount'))->toBe([3000])
        ->and($sale->fresh()->taken)->toBe(0)
        ->and($order->fresh()->problem)->toBe('not_told');
});

it('sends nobody to pay for seats that are on sale again', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $order = $this->lastOrder();
    // The first click has no payment yet, and gives up while the second one is with the provider.
    $order->forceFill(['payment_id' => null])->save();
    Payment::query()->delete();
    $this->provider->meanwhile = fn () => app(BoxOffice::class)->release($order);

    expect(fn () => $this->order($sale, [2]))->toThrow(OrderRefused::class)
        ->and($order->fresh()->status)->toBe(OrderStatus::Released)
        ->and($order->fresh()->payment_id)->toBeNull()
        ->and($sale->fresh()->taken)->toBe(0);
});

it('has no opinion on payments for something else', function () {
    // Postgres throws when it is asked for a uuid that is none.
    $payment = Payment::query()->create([
        'provider' => 'mollie', 'provider_id' => 'tr_course', 'status' => Payment::STATUS_FAILED, 'product' => 'course',
        'amount_cent' => 1000, 'currency' => 'EUR', 'email' => 'gast@example.test',
    ]);
    Mail::fake();

    foreach ([[], ['ticket_order' => 'none'], ['ticket_order' => ['a']]] as $meta) {
        $payment->forceFill(['meta' => $meta])->save();
        event(new PaymentFailed($payment));
        event(new PaymentPaid($payment));
        app(PaymentRefunds::class)->record($payment, 100, 're_'.md5(json_encode($meta)));
    }

    Mail::assertNotSent(Notice::class);
    expect($payment->fresh()->refunded_cent)->toBe(300);
});
