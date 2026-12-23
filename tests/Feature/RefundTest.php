<?php

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Refunds;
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
