<?php

namespace Goldnead\Tickets\Actions;

use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Exceptions\RefundFailed;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Statamic\Actions\Action;

/** Takes tickets back and refunds them. One order: some of them. Several orders: all of theirs. */
class CancelTickets extends Action
{
    protected static $handle = 'tickets_cancel';

    protected $dangerous = true;

    protected $icon = 'x-square';

    public static function title()
    {
        return __('tickets::cp.action.cancel');
    }

    public function visibleTo($item)
    {
        return $item instanceof Order && ($item->status === OrderStatus::Overbooked || self::open($item) !== []);
    }

    public function authorize($user, $item)
    {
        return (bool) $user?->can('refund tickets');
    }

    protected function fieldItems()
    {
        $order = $this->items->count() === 1 ? $this->items->first() : null;

        // Also for a single ticket, and for none. Statamic asks again when the
        // form is sent and drops what has no field any more. If somebody has
        // come in on a ticket in between, the choice would be gone, and the
        // money would go back for all the others.
        if (! $order instanceof Order || $order->status === OrderStatus::Overbooked) {
            return [];
        }

        return ['tickets' => [
            'type' => 'checkboxes',
            'display' => __('tickets::cp.action.cancel_which'),
            'options' => self::open($order),
            'default' => array_keys(self::open($order)),
            'validate' => ['required', 'array', 'min:1'],
        ]];
    }

    public function buttonText()
    {
        return __('tickets::cp.action.cancel_button');
    }

    public function confirmationText()
    {
        return trans_choice('tickets::cp.action.cancel_confirm', $this->items->count());
    }

    public function run($items, $values)
    {
        $refunds = app(Refunds::class);
        $chosen = isset($values['tickets']) ? array_map(intval(...), $values['tickets']) : null;
        $cancelled = 0;
        $failed = [];

        // One that fails must not keep the others from their money.
        foreach ($items as $order) {
            try {
                $cancelled += $refunds->cancel($order, $chosen);
            } catch (RefundFailed $e) {
                $failed[] = $order->number().': '.$e->getMessage();
            }
        }

        if ($failed !== []) {
            throw new RefundFailed(implode(' ', $failed));
        }

        $isUnderWay = $items->contains(fn (Order $order) => $refunds->isUnderWay($order));

        return trans_choice('tickets::cp.action.'.($isUnderWay ? 'refunding' : 'cancelled'), $cancelled);
    }

    /** @return array<int, string> ticket id => label, for every ticket that can still be cancelled */
    private static function open(Order $order): array
    {
        // A marked ticket is on offer again when the provider never answered.
        if ($order->tickets->contains(fn (Ticket $ticket) => $ticket->refund_requested_at !== null) && app(Refunds::class)->isUnderWay($order)) {
            return [];
        }

        return $order->tickets->filter(fn (Ticket $ticket) => $ticket->status === TicketStatus::Valid && $ticket->checked_in_at === null)
            ->mapWithKeys(fn (Ticket $ticket) => [$ticket->id => $ticket->type->name.' · '.$ticket->shortCode()])->all();
    }
}
