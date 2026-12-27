<?php

namespace Goldnead\Tickets\Jobs;

use Carbon\CarbonImmutable;
use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every message about an order except the tickets themselves.
 *
 * `$kind` is a key in `lang/…/mail.php`. It goes to the seller when it ends in
 * `_seller`, or else to the buyer.
 */
class SendNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /** @param array<string, scalar> $data */
    public function __construct(public int $orderId, public string $kind, public array $data = []) {}

    /**
     * Sends it once the news is true: a refund is booked inside a transaction,
     * and nobody is told about one that is rolled back.
     *
     * Throws nothing. The money has moved by then, and a mail server that is
     * down must not make that look like a refund that failed.
     *
     * @param  array<string, scalar>  $data
     */
    public static function tell(int $orderId, string $kind, array $data = []): void
    {
        DB::afterCommit(function () use ($orderId, $kind, $data): void {
            $notice = new self($orderId, $kind, $data);

            try {
                Bus::dispatch($notice);
            } catch (Throwable $e) {
                report($e);
                $notice->failed();
            }
        });
    }

    public function handle(BrandMailer $mailer, Refunds $refunds): void
    {
        $order = Order::query()->findOrFail($this->orderId);
        $isForSeller = str_ends_with($this->kind, '_seller');
        $kind = $this->kind;
        $data = $this->data;

        // The queue can be late, and somebody quicker. What is not true any
        // more is not sent: nobody is asked for money that is back, on its way,
        // or has been seen to.
        if ($kind === 'moved' || $kind === 'called_off' || $isForSeller) {
            $refunds->closeDoor($order->payment_id);
            $order->refresh();
        }

        $isMarked = in_array(Str::beforeLast($kind, '_seller'), explode(',', (string) $order->getRawOriginal('problem')), true);
        $names = fn (Collection $tickets): string => $tickets->map(fn (Ticket $ticket) => $ticket->type->name.' '.$ticket->shortCode())->join(', ');

        if ($kind === 'overbooked_seller') {
            $data['owed_cent'] = $order->status === OrderStatus::Overbooked && ! $refunds->hasToWait($order) ? $refunds->outstanding($order) : 0;
        }

        if ($kind === 'refund_failed_seller' && ($failed = $order->failedRefunds())->isNotEmpty()) {
            // Without those somebody is trying again. If that fails as well,
            // there is another e-mail.
            $data['tickets'] = $names($failed->whereNull('refund_requested_at'));
        }

        if ($kind === 'refund_came_back_seller') {
            $data['tickets'] = $names($order->tickets()->where('cancel_reason', 'refund_came_back')->with('type')->get());
        }

        if ($kind === 'moved') {
            // A refund that is under way can come to nothing, so whoever waits
            // for one hears about the new time as well.
            $data['all_valid'] = $order->validTickets()->count() === $order->goodTickets()->count();
        }

        if ($kind === 'called_off') {
            // Not for free tickets, or when the money is back already. Whoever
            // has been checked in is not refunded along with everybody.
            $data['is_owed'] = $order->validTickets()->where('price_cent', '>', 0)
                ->whereNull('cancel_reason')->whereNull('checked_in_at')->exists();
        }

        if ($kind === 'refunded' && DB::table('payment_refunds')->where('payment_id', $order->payment_id)->whereNotNull('reversed_at')
            // Version 0.2.0 did not say which one it was about.
            ->when($data['refund_id'] ?? null, fn ($query, $id) => $query->where('id', $id))->exists()) {
            // The money has come back. The tickets are gone all the same.
            $kind = 'cancelled';
        }

        $isDone = match ($kind) {
            'overbooked_seller' => $data['owed_cent'] === 0,
            'refund_failed_seller' => ! $isMarked || ($data['tickets'] ?? '') === '',
            'refund_came_back_seller' => ! $isMarked,
            // There and back again before the first e-mail went out.
            'moved' => $order->sale->occurrence->starts_at->equalTo(CarbonImmutable::parse((string) $data['previous']))
                || $order->sale->occurrence->isCancelled() || $order->validTickets()->whereNull('cancel_reason')->doesntExist(),
            default => false,
        };

        if ($order->sale->occurrence->isCancelled()) {
            // Not a matter of seats then.
            $kind = ['overbooked' => 'paid_late', 'overbooked_seller' => 'paid_late_seller'][$kind] ?? $kind;
        }

        $to = $isForSeller ? $order->sale->seller->email : $order->email;

        // Without an address the buyer has been erased in the meantime.
        if ($isDone || $to === null) {
            return;
        }

        $sent = $mailer->send($order->sale->brand_id, $to, $isForSeller ? null : $order->name, (new Notice($order, $kind, $data))
            ->locale($order->locale ?? app()->getLocale()));

        // The brand has no sender address. Trying again would not change that.
        if (! $sent) {
            $this->failed();
        }
    }

    /** Called by the queue as well, after the last try. */
    public function failed(): void
    {
        Order::query()->find($this->orderId)?->flag('not_told');
    }
}
