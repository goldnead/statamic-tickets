<?php

namespace Goldnead\Tickets\Actions;

use Goldnead\Tickets\Jobs\SendTickets;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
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
        return $item instanceof Order && $item->email !== null
            && $item->tickets->contains(fn (Ticket $ticket) => $ticket->admits());
    }

    public function authorize($user, $item)
    {
        return (bool) $user?->can('manage tickets');
    }

    protected function fieldItems()
    {
        // "It never arrived" is a typo in the address more often than not.
        return $this->items->count() !== 1 ? [] : ['email' => [
            'type' => 'text',
            'input_type' => 'email',
            'display' => __('tickets::public.email'),
            'default' => $this->items->first()->email,
            'validate' => ['required', 'email', 'max:191'],
        ]];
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
        foreach ($items as $order) {
            $order->forceFill(['mailed_at' => null, 'email' => $values['email'] ?? $order->email])->save();
            SendTickets::dispatch($order->id);
        }

        return trans_choice('tickets::cp.action.resent', $items->count());
    }
}
