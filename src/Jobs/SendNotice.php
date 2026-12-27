<?php

namespace Goldnead\Tickets\Jobs;

use Goldnead\BrandContext\Sending\BrandMailer;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Mail\Notice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Every message about an order except the tickets themselves.
 *
 * `$kind` is a key in `lang/…/mail.php`.
 */
class SendNotice implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [30, 120, 600, 1800];

    /**
     * @param  string|null  $to  Null for the buyer.
     * @param  array<string, scalar>  $data
     */
    public function __construct(public int $orderId, public string $kind, public ?string $to = null, public array $data = []) {}

    /**
     * Sends it once the news is true: a refund is booked inside a transaction,
     * and nobody is told about one that is rolled back.
     *
     * Throws nothing. The money has moved by then, and a mail server that is
     * down must not make that look like a refund that failed.
     *
     * @param  string|null  $to  Null for the buyer.
     * @param  array<string, scalar>  $data
     */
    public static function tell(int $orderId, string $kind, ?string $to = null, array $data = []): void
    {
        DB::afterCommit(function () use ($orderId, $kind, $to, $data): void {
            $notice = new self($orderId, $kind, $to, $data);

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
        $to = $this->to ?? $order->email;
        $data = $this->data;

        // The buyer's address has been erased in the meantime.
        if ($to === null) {
            return;
        }

        // The queue can be late, and somebody quicker. What is not true any
        // more is not sent: nobody is asked for money that is back, on its way,
        // or has been seen to.
        if ($this->kind === 'moved' || str_ends_with($this->kind, '_seller')) {
            $refunds->closeDoor($order->payment_id);
            $order->refresh();
        }

        $isMarked = in_array(Str::beforeLast($this->kind, '_seller'), explode(',', (string) $order->getRawOriginal('problem')), true);

        if ($this->kind === 'overbooked_seller') {
            $data['owed_cent'] = $order->status === OrderStatus::Overbooked && ! $refunds->hasToWait($order) ? $refunds->outstanding($order) : 0;
        }

        if ($this->kind === 'refund_failed_seller' && ($failed = $order->failedRefunds())->isNotEmpty()) {
            // Without those somebody is trying again. If that fails as well,
            // there is another e-mail.
            $data['tickets'] = $failed->whereNull('refund_requested_at')
                ->map(fn (Ticket $ticket) => $ticket->type->name.' '.$ticket->shortCode())->join(', ');
        }

        if ($this->kind === 'moved') {
            // A refund that is under way can come to nothing, so whoever waits
            // for one hears about the new time as well.
            $data['all_valid'] = $order->validTickets()->count() === $order->goodTickets()->count();
        }

        $isDone = match ($this->kind) {
            'overbooked_seller' => $data['owed_cent'] === 0,
            'refund_failed_seller' => ! $isMarked || ($data['tickets'] ?? '') === '',
            'refund_came_back_seller' => ! $isMarked,
            'moved' => $order->sale->occurrence->isCancelled() || $order->validTickets()->whereNull('cancel_reason')->doesntExist(),
            default => false,
        };

        if ($isDone) {
            return;
        }

        $sent = $mailer->send($order->sale->brand_id, $to, $this->to === null ? $order->name : null, (new Notice($order, $this->kind, $data))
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
