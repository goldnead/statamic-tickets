<?php

use Goldnead\StatamicPayments\Events\PaymentPaid;
use Goldnead\StatamicPayments\Models\Payment;
use Goldnead\StatamicPayments\Models\PaymentItem;
use Goldnead\StatamicPayments\Support\Chargebacks;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\StatamicPayments\Support\RefundRequests;
use Goldnead\StatamicPayments\Support\Refunds as PaymentRefunds;
use Goldnead\Tickets\Door;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| Refunds from two screens and from the provider's own dashboard, the bank, the
| door, lost answers and a server that breaks off: this plays them in random
| order and then asks whether money, tickets and seats still belong together.
|
| A run that fails names its seed and its steps. To play more of them:
| TICKETS_SEEDS=1000-1400 vendor/bin/pest tests/Feature/AnyOrderTest.php
*/

/** One order and what happens to it. */
final class Story
{
    /** @var list<string> */
    public array $steps = [];

    /** @var list<string> Problems somebody has ticked off by hand. */
    public array $done = [];

    /** What they have paid back past the provider. */
    public int $byHand = 0;

    /** Who has come in with the last step. */
    public ?Ticket $entered = null;

    /** @var list<int> The payments of this order, once there are two. */
    private array $both = [];

    private int $number = 0;

    /** @var list<Closure>|null */
    private ?array $kinds = null;

    public function __construct(public Order $order, private Randomizer $dice, private object $provider) {}

    /** @param list<mixed> $from */
    public function pick(array $from): mixed
    {
        return $from === [] ? null : $from[$this->dice->getInt(0, count($from) - 1)];
    }

    public function chance(int $percent): bool
    {
        return $this->dice->getInt(1, 100) <= $percent;
    }

    /** The one the tickets were handed out for. */
    public function payment(): Payment
    {
        return $this->order->refresh()->payment() ?? throw new LogicException('No payment.');
    }

    /** The one that was too many: whichever of the two we heard of last. */
    public function extra(): ?Payment
    {
        return count($this->both) < 2 ? null : Payment::query()->whereKey($this->both)->whereKeyNot($this->payment()->id)->firstOrFail();
    }

    /** What the seller still has. */
    public function left(?Payment $payment = null): int
    {
        $payment ??= $this->payment();
        $taken = DB::table('payment_chargebacks')->where('payment_id', $payment->id);

        // Zero is a bank that does not say how much, and that may be all of it.
        return (clone $taken)->where('amount_cent', 0)->exists() ? 0 : $payment->amount_cent - $payment->refunded_cent - (int) $taken->sum('amount_cent');
    }

    public function step(): string
    {
        // Only a few kinds of steps in one story, or the rare ones never meet.
        $this->kinds ??= array_slice($this->dice->shuffleArray([
            $this->cancel(...), $this->refundOnThePaymentsScreen(...), $this->refundInTheDashboard(...), $this->chargeBack(...), $this->settle(...),
            $this->comeBack(...), $this->scan(...), $this->scan(...), $this->undo(...), $this->wait(...), $this->payTwice(...),
        ]), 0, $this->dice->getInt(3, 8));

        return $this->steps[] = $this->chance(12) ? $this->done() : $this->pick($this->kinds)();
    }

    private function cancel(): string
    {
        $ids = $this->order->tickets()->where('status', TicketStatus::Valid->value)->whereNull('checked_in_at')->pluck('id')->filter(fn () => $this->chance(50))->values()->all();

        if ($this->chance(15) && ! app(Refunds::class)->hasToWait($this->order->refresh())) {
            // The tickets are marked, and the server breaks off before payments hears of it.
            $this->order->validTickets()->whereKey($ids)->whereNull('checked_in_at')->update(['refund_requested_at' => Order::now()]);

            return 'cancel '.implode('+', $ids).': broke off';
        }

        $this->provider->refundFails = $this->pick([null, null, null, 'rejected', 'timeout', 'lost', 'down']);
        $this->provider->refundsLater = $this->chance(50);
        $how = ($this->provider->refundFails ?? 'answered').($this->provider->refundsLater ? ', later' : '');

        try {
            $result = app(Refunds::class)->cancel($this->order->fresh(), $ids);
        } catch (RefundFailed $e) {
            $result = $e->getMessage();
        }

        $this->provider->refundFails = null;

        return 'cancel '.implode('+', $ids)." ({$how}): {$result}";
    }

    private function refundOnThePaymentsScreen(): string
    {
        $payment = $this->payment();
        // Sorted, or the same seed plays another story: the database gives them in the order of a random key.
        $item = $this->pick($payment->items->where('amount_cent', '>', 0)->sortBy('id')->values()->all());
        $this->provider->refundFails = $this->pick([null, null, null, 'timeout', 'lost']);
        $this->provider->refundsLater = $this->chance(50);
        $how = ($this->provider->refundFails ?? 'answered').($this->provider->refundsLater ? ', later' : '');

        try {
            $requests = app(RefundRequests::class);
            $requests->confirm($payment, $requests->preview($payment, [['payment_item_id' => $item->id, 'quantity' => 1]])['token']);
            $result = 'sent';
        } catch (HttpException|ValidationException $e) {
            $result = 'refused, '.$e->getMessage();
        }

        $this->provider->refundFails = null;

        return "payments screen: one of {$item->amount_cent} ({$how}): {$result}";
    }

    private function refundInTheDashboard(): string
    {
        $payment = $this->payment();
        // The provider counts the ones under way as well.
        $sent = array_sum(array_column(array_filter($this->provider->refunds,
            fn (array $refund) => $refund['target'] === $payment->provider_id && ! ($refund['failed'] ?? false)), 'amount'));
        $cent = min($this->left(), $payment->amount_cent - $sent, $this->pick([500, 1500, 100000]));

        if ($cent <= 0) {
            return 'dashboard refund: nothing left';
        }

        $id = 're_dashboard_'.++$this->number;
        $this->provider->refunds[] = ['id' => $id, 'amount' => $cent, 'target' => $payment->provider_id, 'token' => ''];

        if ($this->chance(30)) {
            $this->noteRefund($payment, $id, $cent);

            return "dashboard refund {$cent}, nobody told";
        }

        app(PaymentRefunds::class)->record($payment, $cent, $id);

        return "dashboard refund {$cent}";
    }

    private function chargeBack(): string
    {
        // Often just what was not used: then the seller is owed nothing, until a wrong tap is taken back.
        $used = (int) $this->order->tickets()->whereNotNull('checked_in_at')->sum('price_cent');
        $cent = min($this->left(), $this->pick([500, 1500, 100000, ...($used > 0 ? array_fill(0, 4, $this->left() - $used) : [])]));

        if ($cent <= 0) {
            return 'chargeback: nothing left';
        }

        $cent = $this->chance(10) ? 0 : $cent;
        $id = 'chb_'.++$this->number;

        if ($this->chance(30)) {
            $this->noteChargeback($this->payment(), $id, $cent);

            return "chargeback {$cent}, nobody told";
        }

        app(Chargebacks::class)->record($this->payment(), $id, $cent);

        return "chargeback {$cent}";
    }

    /** The provider is through with a refund, one way or the other. */
    private function settle(): string
    {
        $index = $this->pick(array_keys(array_filter($this->provider->refunds, fn (array $refund) => $refund['pending'] ?? false)));

        if ($index === null) {
            return 'provider: nothing open';
        }

        unset($this->provider->refunds[$index]['pending']);

        if ($failed = $this->chance(30)) {
            $this->provider->refunds[$index]['failed'] = true;
        }

        $refund = $this->provider->refunds[$index];
        $isTold = $this->chance(70);

        if ($isTold) {
            $failed ? app(PaymentRefunds::class)->releaseFailed($this->payment(), $refund) : app(PaymentRefunds::class)->fromProvider($this->payment(), $refund);
        }

        return "provider: {$refund['id']} ".($failed ? 'failed' : 'is through').($isTold ? '' : ', no notice');
    }

    /** A refund that was through comes back. */
    private function comeBack(): string
    {
        $booked = DB::table('payment_refunds')->where('payment_id', $this->order->payment_id)->whereNull('reversed_at')->pluck('reference')->all();
        $index = $this->pick(array_keys(array_filter($this->provider->refunds, fn (array $refund) => in_array($refund['id'], $booked, true))));

        if ($index === null) {
            return 'nothing to come back';
        }

        $this->provider->refunds[$index]['failed'] = true;
        app(PaymentRefunds::class)->releaseFailed($this->payment(), $this->provider->refunds[$index]);

        return "{$this->provider->refunds[$index]['id']} came back";
    }

    /** The order is paid a second time, and later the money of that goes back, one way or the other. */
    private function payTwice(): string
    {
        $extra = $this->extra();

        if ($extra === null) {
            $first = $this->payment();
            $second = $first->replicate(['checkout_key', 'refunded_cent', 'refunded_at', 'charged_back_at'])
                ->forceFill(['provider_id' => 'tr_second_'.$first->id, 'status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now()]);
            $second->save();
            $first->items->each(fn (PaymentItem $item) => $item->replicate()->forceFill(['payment_id' => $second->id])->save());
            $this->both = [$first->id, $second->id];

            // Or the server broke off, or the bank was quicker than the notice.
            if ($isTold = $this->chance(50)) {
                event(new PaymentPaid($second));
            }

            return 'paid twice'.($isTold ? '' : ', nobody told');
        }

        $cent = min($this->left($extra), $this->pick([500, 100000]));

        if ($cent <= 0) {
            return 'extra payment: nothing left';
        }

        $id = 'extra_'.++$this->number;
        $isTold = $this->chance(70);
        $told = $isTold ? '' : ', nobody told';

        if ($this->chance(50)) {
            $cent = $this->chance(20) ? 0 : $cent;
            $isTold ? app(Chargebacks::class)->record($extra, $id, $cent) : $this->noteChargeback($extra, $id, $cent);

            return "chargeback {$cent} of the extra payment{$told}";
        }

        $this->provider->refunds[] = ['id' => $id, 'amount' => $cent, 'target' => $extra->provider_id, 'token' => ''];
        $isTold ? app(PaymentRefunds::class)->record($extra, $cent, $id) : $this->noteRefund($extra, $id, $cent);

        return "dashboard refund {$cent} of the extra payment{$told}";
    }

    /** Payments has it, and the server broke off before anybody was told. */
    private function noteRefund(Payment $payment, string $id, int $cent): void
    {
        DB::table('payment_refunds')->insert(['payment_id' => $payment->id, 'reference' => $id, 'amount_cent' => $cent, 'booked_cent' => $cent, 'created_at' => now()]);
        $payment->forceFill(['refunded_cent' => $payment->refunded_cent + $cent, 'refunded_at' => now()])->save();
    }

    private function noteChargeback(Payment $payment, string $id, int $cent): void
    {
        DB::table('payment_chargebacks')->insert(['payment_id' => $payment->id, 'reference' => $id, 'amount_cent' => $cent, 'created_at' => now()]);

        // Or a listener threw, and payments has taken it off again.
        if ($this->chance(50)) {
            Payment::query()->whereKey($payment->id)->whereNull('charged_back_at')->update(['charged_back_at' => now()]);
        }
    }

    public function isChargedBack(): bool
    {
        return DB::table('payment_chargebacks')->where('payment_id', $this->payment()->id)->exists();
    }

    private function scan(): string
    {
        $ticket = $this->pick($this->order->tickets()->get()->all());

        $result = app(Door::class)->scan($this->order->sale, $ticket->code)['result'];
        $this->entered = $result === 'ok' ? $ticket : null;

        return "scan {$ticket->id}: {$result}";
    }

    private function undo(): string
    {
        $ticket = $this->pick($this->order->tickets()->whereNotNull('checked_in_at')->get()->all());

        if ($ticket === null) {
            return 'undo: nobody inside';
        }

        app(Door::class)->undo($ticket);

        return "undo {$ticket->id}";
    }

    private function done(): string
    {
        $order = $this->order->fresh();
        $problem = $order->problem;

        if ($problem === null) {
            return 'done: no problem';
        }

        // Whoever pays by hand pays what the screen says.
        $owed = in_array($problem, ['rest_owed', 'refund_came_back'], true) ? max(0, $this->owed()) : 0;
        $words = (string) app(Refunds::class)->problem($order);
        // An amount without a ticket may be a goodwill gesture. Then it names none.
        $isClear = DB::table('payment_refunds')->where('payment_id', $order->payment_id)->whereNull('reversed_at')->whereNull('lines')->doesntExist()
            || $this->left() - $this->byHand === $this->owed();

        if (! app(Refunds::class)->done($order, $order->state())) {
            return "done: {$problem}, not yet";
        }

        test()->assertSame($owed > 0 && $isClear, str_contains($words, Money::display($owed, $order->currency)), "\"{$words}\", and it is {$owed}".$this->tell());
        $this->done[] = $problem;
        $this->byHand += $owed;

        return "done: {$problem}, {$owed} by hand";
    }

    /** What the seller has and nobody has a ticket for. What was used is paid for, unless it was refunded. */
    public function owed(): int
    {
        return $this->left() - $this->byHand - (int) $this->order->tickets()->where('status', TicketStatus::Valid->value)
            ->where(fn ($query) => $query->whereNull('cancel_reason')->orWhere('cancel_reason', 'chargeback'))->sum('price_cent');
    }

    private function wait(): string
    {
        $minutes = $this->pick([1, 16, 90, 1500]);
        test()->travel($minutes)->minutes();
        Artisan::call('tickets:release');

        if ($minutes >= 60) {
            Artisan::call('tickets:refunds');
        }

        return "{$minutes} minutes";
    }

    /** Everybody has answered, and the scheduler has run. */
    public function calmDown(): void
    {
        foreach (array_keys($this->provider->refunds) as $index) {
            unset($this->provider->refunds[$index]['pending']);
        }

        foreach (['tickets:refunds', 'tickets:release', 'tickets:release'] as $command) {
            test()->travel(61)->minutes();
            Artisan::call($command);
        }
    }

    public function tell(): string
    {
        $tickets = $this->order->tickets()->get()->map(fn (Ticket $ticket) => "  {$ticket->id}: {$ticket->price_cent} {$ticket->status->value}"
            .($ticket->checked_in_at ? ' used' : '').($ticket->refund_requested_at ? ' marked' : '')." {$ticket->cancel_reason} {$ticket->refund_id}");
        $order = $this->order->fresh();

        return "\n- ".implode("\n- ", $this->steps)."\n{$order->status->value}, problems: {$order->getRawOriginal('problem')}, left: {$this->left()}\n".$tickets->join("\n");
    }
}

/** True after every single step. */
function expectSeatsAndDoorToBeRight(Story $story, string $which): void
{
    if ($story->entered !== null) {
        $payment = $story->payment();
        $onItsWay = (int) DB::table('payment_refund_requests')->where('payment_id', $payment->id)->sum('amount_cent');
        $isGone = $payment->refunded_cent + $onItsWay >= $payment->amount_cent || $story->isChargedBack();
        test()->assertFalse($isGone && $story->entered->price_cent > 0, "Somebody came in for nothing, {$which}".$story->tell());
    }

    // Whoever is inside has a seat, whatever became of the money.
    test()->assertSame(0, $story->order->tickets()->whereNotNull('checked_in_at')->where('status', '!=', TicketStatus::Valid->value)->count(), "A used ticket is cancelled, {$which}".$story->tell());

    $sale = $story->order->sale->fresh();
    $counts = [TicketStatus::Held->value, TicketStatus::Valid->value];
    test()->assertSame($sale->tickets()->whereIn('status', $counts)->count(), $sale->taken, "Seats, {$which}".$story->tell());

    foreach ($sale->types as $type) {
        test()->assertSame(Ticket::query()->where('type_id', $type->id)->whereIn('status', $counts)->count(), $type->taken, "Seats of a type, {$which}".$story->tell());
    }

    $story->entered = null;
}

/** True once nothing is under way any more. */
function expectMoneyToBeRight(Story $story, string $which): void
{
    $order = $story->order->fresh();
    $say = fn (string $what) => "{$what}, {$which}".$story->tell();
    $problems = explode(',', (string) $order->getRawOriginal('problem'));
    $payment = $story->payment();
    $left = $story->left();
    $tickets = $order->tickets()->get();
    $valid = $tickets->where('status', TicketStatus::Valid);
    $good = (int) $valid->whereNull('cancel_reason')->sum('price_cent');
    $isMoney = fn (array $problems) => array_intersect($problems, ['rest_owed', 'refund_came_back']) !== [];

    test()->assertSame(0, DB::table('payment_refund_requests')->where('payment_id', $payment->id)->count(), $say('A refund is still open'));
    test()->assertSame(0, $valid->whereNotNull('refund_requested_at')->count(), $say('A ticket is still marked'));
    test()->assertSame([$order->id => $payment->amount_cent - $left + $story->byHand], app(Refunds::class)->returned(collect([$order])), $say('What the buyer has back'));

    if (($extra = $story->extra()) !== null && $story->left($extra) > 0) {
        test()->assertContains('paid_twice', [...$problems, ...$story->done], $say('Paid twice, and nobody says so'));
    } else {
        test()->assertNotContains('paid_twice', $problems, $say('Not paid twice any more'));
    }

    if ($order->status !== OrderStatus::Paid) {
        test()->assertSame($story->owed() > 0 ? OrderStatus::Overbooked : OrderStatus::Refunded, $order->status, $say('Overbooked or not'));
        // Payments refunds nothing after a chargeback, so the button is no help and a person has to know.
        test()->assertSame($story->owed() > 0 && $story->isChargedBack(), in_array('rest_owed', $problems, true), $say('The rest of an overbooked order'));

        return;
    }

    $isTooMuch = $story->owed() > 0;
    $price = (int) $valid->whereIn('cancel_reason', [null, 'chargeback'])->sum('price_cent');
    test()->assertSame(max(0, min($price, $left - $story->byHand)), app(Refunds::class)->revenue($order->sale), $say('Revenue'));

    if ($isTooMuch) {
        test()->assertTrue($isMoney($problems), $say("{$story->owed()} is owed and nobody says so"));
    } else {
        test()->assertNotContains('rest_owed', $problems, $say('Nothing is owed any more'));
    }

    // Who believes one of these pays by hand, and the buyer has the money already.
    if ($left <= 0 || ($story->isChargedBack() && ! $isTooMuch)) {
        test()->assertSame([], array_intersect(['rest_owed', 'refund_came_back'], $problems), $say('It says pay, and nothing is owed'));
        test()->assertSame(0, $valid->whereNull('cancel_reason')->where('price_cent', '>', 0)->where('refund_failed', true)->count(), $say('It says refund, and nothing is left'));
    }

    // Another refund that works does not make up for it.
    $hasFailed = $valid->whereNull('cancel_reason')->contains('refund_failed', true);
    test()->assertSame($hasFailed, in_array('refund_failed', $problems, true), $say('A refund that failed'));

    // Somebody has a ticket and the seller has no money for it. A goodwill refund does that.
    $goodwill = (int) DB::table('payment_refunds')->where('payment_id', $payment->id)->whereNull('reversed_at')->whereNull('lines')->sum('booked_cent');
    // Less than nothing is left when a refund was under way while the bank took the money.
    test()->assertLessThanOrEqual(max(0, $left) + $goodwill, $good, $say('A ticket without money'));

    if ($story->isChargedBack() || $payment->refunded_cent >= $payment->amount_cent) {
        test()->assertSame(0, $valid->whereNull('checked_in_at')->where('price_cent', '>', 0)->count(), $say('A ticket still opens the door'));
    }

    if ($valid->whereNotNull('cancel_reason')->where('price_cent', '>', 0)->isNotEmpty()) {
        test()->assertTrue(in_array('used_and_refunded', [...$problems, ...$story->done], true), $say('Used and refunded, and nobody says so'));
    } else {
        test()->assertNotContains('used_and_refunded', $problems, $say('Nobody is inside for nothing any more'));
    }

    // Every refund that names tickets has them, and each ticket went once. Unless one was paid by hand
    // and then on the payments screen as well, which the README warns of.
    if (! $story->isChargedBack() && ! in_array('refund_came_back', $story->done, true)) {
        foreach (DB::table('payment_refunds')->where('payment_id', $payment->id)->whereNull('reversed_at')->whereNotNull('lines')->get() as $booking) {
            $quantity = array_sum(array_column(json_decode($booking->lines, true), 'quantity'));
            test()->assertSame($quantity, $tickets->where('refund_id', $booking->id)->where('price_cent', '>', 0)->count(), $say("Refund {$booking->reference} and its tickets"));
        }
    }
}

it('keeps money, tickets and seats together whatever happens in whatever order', function (int $from, int $to) {
    Mail::fake();

    foreach (range($from, $to) as $seed) {
        $dice = new Randomizer(new Mt19937($seed));
        $this->provider->refunds = [];
        $sale = $this->sale([], [
            ['name' => 'Normalpreis', 'price_cent' => 1500],
            ['name' => 'Ermäßigt', 'price_cent' => 950],
            ['name' => 'Kind', 'price_cent' => 0],
        ]);
        $this->order($sale, [$dice->getInt(1, 3), $dice->getInt(0, 2), $dice->getInt(0, 1)], "browser-{$seed}");
        $story = new Story($this->lastOrder(), $dice, $this->provider);

        if ($story->chance(20)) {
            // Paid, and nobody has told us yet. The first run of the scheduler finds it.
            $story->payment()->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'fulfilled_at' => now()]);
            $story->steps[] = 'paid, nobody told';
        } else {
            if ($story->chance(20)) {
                // The reservation has run out, and somebody else has the seats.
                $story->order->forceFill(['expires_at' => now()->subDays(3)])->save();
                $this->provider->closes = false;
                Artisan::call('tickets:release');
                $sale->forceFill(['capacity' => 0])->save();
                $story->steps[] = 'overbooked';
            }

            $this->providerSays(Payment::STATUS_PAID);
        }

        foreach (range(1, $dice->getInt(3, 12)) as $i) {
            try {
                $story->step();
            } catch (Throwable $e) {
                throw new RuntimeException("Seed {$seed}: {$e->getMessage()}".$story->tell(), previous: $e);
            }

            expectSeatsAndDoorToBeRight($story, "seed {$seed}");
        }

        $story->calmDown();
        expectSeatsAndDoorToBeRight($story, "seed {$seed}");
        expectMoneyToBeRight($story, "seed {$seed}");
    }
})->with(function (): array {
    [$from, $to] = array_map(intval(...), explode('-', (string) (getenv('TICKETS_SEEDS') ?: '1-100')));

    return array_map(fn (array $seeds) => [min($seeds), max($seeds)], array_chunk(range($from, $to), 25));
});
