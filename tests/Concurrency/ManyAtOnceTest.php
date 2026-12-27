<?php

use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\RefundRequests;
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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

it('lets in whoever came before the refund, and nobody after it', function (bool $fromTicketScreen, bool $isBooked) {
    // Two kinds, so that marking the wrong one shows.
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [1, 1]);
    [$adult, $reduced] = $order->tickets->all();
    $this->provider->refundsLater = ! $isBooked;

    $answers = $this->atOnce(8, function (int $i) use ($sale, $order, $adult, $reduced, $fromTicketScreen) {
        if ($i > 1) {
            return app(Door::class)->scan($sale, ($i % 2 ? $adult : $reduced)->code)['result'];
        }

        // Two people refund: the first one always this ticket, the other one the other kind.
        try {
            if ($i === 1) {
                return 'took '.app(Refunds::class)->cancel($order, [$reduced->id]);
            }

            if ($fromTicketScreen) {
                return 'took '.app(Refunds::class)->cancel($order, [$adult->id]);
            }

            $requests = app(RefundRequests::class);
            $payment = $order->payment();
            $item = $payment->items->firstWhere('amount_cent', 1500);
            $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $item->id, 'quantity' => 1]])['token']);

            return 'took 1';
        } catch (RefundFailed|HttpException|ValidationException) {
            return 'refused';
        }
    });

    foreach ($answers as $answer) {
        expect($answer)->toBeIn(['ok', 'used', 'cancelled', 'took 0', 'took 1', 'refused']);
    }

    // Each ticket on its own: is its money gone or going, and did somebody come in on it?
    $lines = DB::table('payment_refunds')->pluck('lines')->concat(DB::table('payment_refund_requests')->pluck('lines'))
        ->flatMap(fn (string $json) => json_decode($json, true))->pluck('amount_cent')->all();

    foreach ([[$adult, 1500, [3, 5, 7]], [$reduced, 950, [2, 4, 6]]] as [$ticket, $cent, $doors]) {
        $ticket->refresh();
        $entries = count(array_filter($doors, fn (int $i) => $answers[$i] === 'ok'));
        $isRefunded = in_array($cent, $lines, true);

        expect($entries)->toBe($ticket->checked_in_at === null ? 0 : 1);

        if (! $isRefunded) {
            // Nothing happened to its money, so nothing happened to the ticket.
            expect($ticket->status)->toBe(TicketStatus::Valid)->and($ticket->cancel_reason)->toBeNull();
        } elseif ($entries === 1) {
            // In before it. The seat stays taken, and once it is booked somebody has to look.
            expect($ticket->status)->toBe(TicketStatus::Valid)->and($ticket->cancel_reason)->toBe($isBooked ? 'refunded' : null);
        } elseif ($isBooked) {
            expect($ticket->status)->toBe(TicketStatus::Cancelled);
        }

        // Whatever came first: nobody comes in on it any more.
        if ($isRefunded) {
            expect(app(Door::class)->scan($sale, $ticket->code)['result'])->not->toBe('ok');
        }
    }

    // Nothing twice.
    expect(count($lines))->toBe(count(array_unique($lines)));
    expectSeatsToAddUp($sale);
})->with(['from the ticket screen' => true, 'from the payments screen' => false])
    ->with(['booked at once' => true, 'under way' => false])->repeat(3);

it('takes a wrong tap back while the bank takes the money', function () {
    $sale = $this->sale();
    $order = $this->paidOrder($sale, [2]);
    [$first, $second] = $order->tickets->all();
    app(Door::class)->admit($first);
    app(Door::class)->admit($second);
    $payment = $order->payment();

    $answers = $this->atOnce(9, function (int $i) use ($payment, $first, $second) {
        match ($i % 3) {
            0 => app(Door::class)->undo($first->fresh()),
            1 => app(Door::class)->undo($second->fresh()),
            2 => app(Chargebacks::class)->record($payment, 'chb_1', 3000),
        };

        return 'done';
    });

    expect(array_unique($answers))->toBe(['done'])
        ->and($order->tickets()->where('status', TicketStatus::Cancelled->value)->whereNull('checked_in_at')->count())->toBe(2);
    expectSeatsToAddUp($sale);
})->repeat(5);

it('keeps saying "paid twice" when the refund comes back while the scheduler runs', function () {
    $order = $this->paidOrder($this->sale(), [1]);
    $second = $order->payment()->replicate(['checkout_key'])->forceFill(['provider_id' => 'tr_second']);
    $second->save();
    app(BoxOffice::class)->confirm($second);
    app(PaymentRefunds::class)->record($second, 1500, 're_second');
    // The scheduler had picked the order before the mark went.
    $order->flag('paid_twice');
    $signal = sys_get_temp_dir().'/tickets-signal-'.bin2hex(random_bytes(6));

    $answers = $this->atOnce(2, function (int $i) use ($second, $signal) {
        if ($i === 0) {
            // Stops for a moment after it has seen that the money is back.
            DB::listen(function (QueryExecuted $query) use ($signal): void {
                if (str_contains($query->sql, 'meta') && ! file_exists($signal)) {
                    touch($signal);
                    usleep(500_000);
                }
            });
            app(Refunds::class)->recover();

            return file_exists($signal) ? 'done' : 'never looked';
        }

        for ($wait = 0; $wait < 500 && ! file_exists($signal); $wait++) {
            usleep(10_000);
            clearstatcache();
        }

        app(PaymentRefunds::class)->releaseFailed($second->fresh(), ['id' => 're_second', 'amount' => 1500]);

        return 'done';
    });
    unlink($signal);

    expect(array_unique($answers))->toBe(['done'])->and($order->fresh()->problem)->toBe('paid_twice');
});

it('lets one ticket in at one of eight doors', function () {
    $sale = $this->sale([], [['name' => 'Frei', 'price_cent' => 0]]);
    $this->order($sale, [1]);
    $code = Ticket::query()->firstOrFail()->code;

    $answers = array_count_values($this->atOnce(8, fn () => app(Door::class)->scan($sale, $code)['result']));

    expect($answers)->toEqual(['ok' => 1, 'used' => 7]);
});
