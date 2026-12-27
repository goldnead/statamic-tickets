<?php

namespace Goldnead\Tickets\Actions;

use Goldnead\Tickets\Jobs\SendTickets;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Statamic\Actions\Action;

/** Sends the tickets again, to a corrected address if need be. */
class ResendTickets extends Action
{
    protected static $handle = 'tickets_resend';

    protected $icon = 'mail';

    public static function title()
    {
        return __('tickets::cp.action.resend');
    }

    public function visibleTo($item)
    {
        return $item instanceof Order && $item->email !== null && ! $item->sale->occurrence->isCancelled()
            && $item->tickets->contains(fn (Ticket $ticket) => $ticket->isGood());
    }

    public function authorize($user, $item)
    {
        return (bool) $user?->can('manage tickets');
    }

    protected function fieldItems()
    {
        // "It never arrived" is a typo in the address more often than not.
        return $this->items->count() !== 1 ? [] : [
            'email' => [
                'type' => 'text',
                'input_type' => 'email',
                'display' => __('tickets::public.email'),
                'default' => $this->items->first()->email,
                'validate' => ['required', 'email', 'max:191'],
            ],
            // Somebody else may correct it, or erase it, while the form is open.
            'seen' => ['type' => 'hidden', 'default' => $this->items->first()->email],
        ];
    }

    public function buttonText()
    {
        return __('tickets::cp.action.resend_button');
    }

    public function confirmationText()
    {
        return trans_choice('tickets::cp.action.resend_confirm', $this->items->count());
    }

    public function run($items, $values)
    {
        $changed = $items->reject(fn (Order $order) => $this->send($order, $values['email'] ?? null, $values['seen'] ?? null));

        if ($changed->isNotEmpty()) {
            throw new RuntimeException(__('tickets::cp.action.resend_changed', ['orders' => $changed->map->number()->join(', ')]));
        }

        return trans_choice('tickets::cp.action.resent', $items->count());
    }

    /** @return bool False when the order has another address now, or none, or no ticket that is good, or when its date is called off. */
    private function send(Order $order, ?string $email, ?string $seen): bool
    {
        app(Refunds::class)->closeDoor($order->payment_id);

        return DB::transaction(function () use ($order, $email, $seen): bool {
            $order = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($order->email === null || ($email !== null && $order->email !== $seen)
                || $order->sale->occurrence->isCancelled() || $order->goodTickets()->isEmpty()) {
                return false;
            }

            $order->forceFill(['mailed_at' => null, 'email' => $email ?? $order->email])->save();
            SendTickets::dispatch($order->id);

            return true;
        }, 3);
    }
}
