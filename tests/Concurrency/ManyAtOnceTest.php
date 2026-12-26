<?php

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Goldnead\Tickets\Support\Quote;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The counters say what the tickets say, and nobody is over the limit. */
function expectSeatsToAddUp(Sale $sale): void
{
    $sale = $sale->fresh();
    $taken = fn ($query) => $query->whereIn('status', [TicketStatus::Held->value, TicketStatus::Valid->value])->count();

    expect($sale->taken)->toBe($taken($sale->tickets()))->toBeLessThanOrEqual($sale->capacity);

    foreach ($sale->types as $type) {
        expect($type->taken)->toBe($taken(Ticket::query()->where('type_id', $type->id)));

        if ($type->quota !== null) {
            expect($type->taken)->toBeLessThanOrEqual($type->quota);
        }
    }
}

it('sells the last seat once', function () {
    $sale = $this->sale(['capacity' => 1]);
    // Both have the order page open and see one free seat.
    $quote = Quote::for($sale, [$sale->types[0]->uuid => 1]);

    $answers = $this->atOnce(2, function (int $i) use ($quote) {
        try {
            app(BoxOffice::class)->order($quote, "Gast {$i}", "gast{$i}@example.test", "browser-{$i}");

            return 'sold';
        } catch (OrderRefused $e) {
            return $e->getMessage();
        }
    });

    expect($answers)->toEqualCanonicalizing(['sold', __('tickets::public.refused.just_gone')]);
    expectSeatsToAddUp($sale);
})->repeat(5);

it('sells 10 seats to 30 buyers, 10 times', function () {
    $sale = $this->sale(['capacity' => 10]);
    $quote = Quote::for($sale, [$sale->types[0]->uuid => 1]);

    $answers = array_count_values($this->atOnce(30, function (int $i) use ($quote) {
        try {
            app(BoxOffice::class)->order($quote, "Gast {$i}", "gast{$i}@example.test", "browser-{$i}");

            return 'sold';
        } catch (OrderRefused) {
            return 'refused';
        }
    }));

    expect($answers)->toEqual(['sold' => 10, 'refused' => 20]);
    expectSeatsToAddUp($sale);
});

it('keeps count while people buy both kinds, give up and get refunds', function () {
    $sale = $this->sale(['capacity' => 24], [
        ['name' => 'Normalpreis', 'price_cent' => 1500],
        ['name' => 'Ermäßigt', 'price_cent' => 950, 'quota' => 8],
    ]);

    // Eight orders that are given up or refunded while the others buy.
    $open = [];

    foreach (range(0, 3) as $i) {
        $this->order($sale, [1, 1], "early-{$i}");
        $open[] = $this->lastOrder()->id;
    }

    $free = $this->sale(['capacity' => 10], [['name' => 'Frei', 'price_cent' => 0]]);
    $paid = [];

    foreach (range(0, 3) as $i) {
        $this->order($free, [2], "free-{$i}");
        $paid[] = $this->lastOrder()->id;
    }

    $answers = $this->atOnce(28, function (int $i) use ($sale, $free, $open, $paid) {
        try {
            match (true) {
                $i < 4 => app(BoxOffice::class)->release(Order::query()->findOrFail($open[$i])),
                $i < 8 => app(Refunds::class)->cancel(Order::query()->findOrFail($paid[$i - 4])),
                $i < 12 => $this->order($free, [2], "browser-{$i}"),
                // The two kinds in turned order, which is how a deadlock starts.
                $i % 2 === 0 => $this->order($sale, [2, 1], "browser-{$i}"),
                default => app(BoxOffice::class)->order(Quote::for($sale->fresh(), [
                    $sale->types[1]->uuid => 1, $sale->types[0]->uuid => 1,
                ]), 'Gerda Gast', 'gast@example.test', "browser-{$i}"),
            };

            return 'done';
        } catch (OrderRefused) {
            return 'done';
        }
    });

    expect(array_unique($answers))->toBe(['done']);
    expectSeatsToAddUp($sale);
    expectSeatsToAddUp($free);
});

it('makes one order of five clicks, on the last seats too', function () {
    $sale = $this->sale(['capacity' => 2]);
    $quote = Quote::for($sale, [$sale->types[0]->uuid => 2]);

    $answers = $this->atOnce(5, fn () => app(BoxOffice::class)->order($quote, 'Gerda Gast', 'gast@example.test', 'one-browser'));

    // All five end up at the same payment.
    expect(array_unique($answers))->toBe([$this->lastOrder()->payment()->meta['checkout_url']])
        ->and(Order::query()->count())->toBe(1)
        ->and($sale->fresh()->taken)->toBe(2);
    expectSeatsToAddUp($sale);
});

it('hands out the tickets once when the provider reports six times', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $payment = Payment::query()->firstOrFail();

    $answers = $this->atOnce(6, function () use ($payment) {
        app(BoxOffice::class)->confirm($payment);

        return 'done';
    });

    expect(array_unique($answers))->toBe(['done'])
        ->and($this->lastOrder()->status)->toBe(OrderStatus::Paid)
        ->and($this->lastOrder()->validTickets()->count())->toBe(2);
    expectSeatsToAddUp($sale);
});

it('either sells or releases when both happen at once', function () {
    $sale = $this->sale();
    $this->order($sale, [2]);
    $payment = Payment::query()->firstOrFail();
    $order = $this->lastOrder();

    $answers = $this->atOnce(6, function (int $i) use ($payment, $order) {
        $i % 2 ? app(BoxOffice::class)->confirm($payment) : app(BoxOffice::class)->release($order);

        return 'done';
    });

    // There is room, so whoever comes first: the buyer has paid and gets in.
    expect(array_unique($answers))->toBe(['done'])->and($order->fresh()->status)->toBe(OrderStatus::Paid);
    expectSeatsToAddUp($sale);
})->repeat(3);

it('ends the same whatever comes first, the money or its way back', function (bool $bankTakesIt) {
    $sale = $this->sale([], [['name' => 'Normalpreis', 'price_cent' => 1500], ['name' => 'Kind', 'price_cent' => 0]]);
    $this->order($sale, [2, 1]);
    $order = $this->lastOrder();
    $child = $order->tickets[2]->id;
    $order->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now()]);
    $payment = $order->payment();
    $line = [['payment_item_id' => $payment->items->firstWhere('amount_cent', 1500)->id, 'quantity' => 1, 'amount_cent' => 1500]];

    $answers = $this->atOnce(12, function (int $i) use ($order, $payment, $line, $child, $bankTakesIt) {
        try {
            match (true) {
                $i % 4 === 0 => app(BoxOffice::class)->confirm($payment),
                $i % 4 === 1 => app(PaymentRefunds::class)->record($payment, 1500, 're_one', $line),
                $i % 4 === 2 && $bankTakesIt => app(Chargebacks::class)->record($payment, 'chb_1', 1500),
                default => app(Refunds::class)->cancel($order->fresh(), [$child]),
            };
        } catch (RefundFailed) {
            // Somebody else is refunding this order right now.
        }

        return 'done';
    });

    expect(array_unique($answers))->toBe(['done'])
        ->and($order->fresh()->status)->toBe(OrderStatus::Paid)
        ->and($order->validTickets()->where('price_cent', '>', 0)->count())->toBe($bankTakesIt ? 0 : 1);
    expectSeatsToAddUp($sale);
})->with(['refund' => false, 'refund and chargeback' => true])->repeat(5);

it('gives nobody both entry and money', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1]);
    $this->provider->refundsLater = true;
    $code = $order->tickets[0]->code;

    $answers = $this->atOnce(6, function (int $i) use ($sale, $order, $code) {
        if ($i > 0) {
            return app(Door::class)->scan($sale, $code)['result'];
        }

        // What payments does when somebody presses "refund" on its screen.
        return DB::transaction(function () use ($order): string {
            $payment = Payment::query()->lockForUpdate()->findOrFail($order->payment_id);
            DB::table('payment_refund_requests')->insert([
                'payment_id' => $payment->id, 'token' => (string) Str::uuid(), 'amount_cent' => 1500, 'created_at' => now(),
                'lines' => json_encode([['payment_item_id' => $payment->items[0]->id, 'quantity' => 1, 'amount_cent' => 1500]]),
            ]);

            return $order->tickets()->whereNotNull('checked_in_at')->exists() ? 'refund after entry' : 'refund';
        });
    });

    // Somebody who came in before the refund was asked for is inside. Nobody comes in after it.
    expect($answers[0])->toBe(in_array('ok', $answers, true) ? 'refund after entry' : 'refund');
})->repeat(5);

it('lets one ticket in at one of eight doors', function () {
    $sale = $this->sale([], [['name' => 'Frei', 'price_cent' => 0]]);
    $this->order($sale, [1]);
    $code = Ticket::query()->firstOrFail()->code;

    $answers = array_count_values($this->atOnce(8, fn () => app(Door::class)->scan($sale, $code)['result']));

    expect($answers)->toEqual(['ok' => 1, 'used' => 7]);
});
