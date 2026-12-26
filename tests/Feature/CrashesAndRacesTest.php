<?php

use Goldnead\StatamicPayments\Events\PaymentFailed;
use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Mail\TicketsMail;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Refunds;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

/*
| Two things at the same moment, or a server that breaks off halfway. What can
| be played through in one process is here; the rest is in tests/Concurrency.
*/

/** One ticket back, from the payments screen and not from the ticket screen. */
function refundOneOnThePaymentsScreen(Order $order): void
{
    $requests = app(RefundRequests::class);
    $payment = $order->payment();
    $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $payment->items[0]->id, 'quantity' => 1]])['token']);
}

/** Payments has noted the money, and the process ended before anybody was told. */
function breakOffAfterThePayment(Order $order): void
{
    $order->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now()]);
}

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
    breakOffAfterThePayment($order);
    app(Chargebacks::class)->record($order->payment(), 'chb_1', 3000);

    event(new PaymentPaid($order->payment()));

    expect($order->validTickets()->count())->toBe(0)->and($sale->fresh()->taken)->toBe(0);
});

it('sends the money for one ticket once when two people refund at the same moment', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    $isFirst = true;

    // The ticket is marked. Before its money is asked for, somebody else is quicker.
    Event::listen(TransactionCommitted::class, function () use (&$isFirst, $order): void {
        if ($isFirst) {
            $isFirst = false;
            refundOneOnThePaymentsScreen($order);
        }
    });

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

    // It was a wrong tap. Nobody is inside, and nobody gets in on it any more.
    app(Door::class)->undo($ticket->fresh());

    expect($ticket->fresh()->status)->toBe(TicketStatus::Cancelled)
        ->and($sale->fresh()->taken)->toBe(0)
        ->and(app(Door::class)->scan($sale, $ticket->code)['result'])->toBe('cancelled');
})->with([
    'refund' => [refundOneOnThePaymentsScreen(...)],
    'chargeback' => [fn (Order $order) => app(Chargebacks::class)->record($order->payment(), 'chb_1', 1500)],
]);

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
