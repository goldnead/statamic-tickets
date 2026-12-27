<?php

namespace Goldnead\Tickets\Integrations;

use Goldnead\Accounts\Contracts\ContributesPersonalData;
use Goldnead\Accounts\Contracts\ErasesPersonalData;
use Goldnead\Accounts\PersonalData\ErasureResult;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Refunds;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Statamic\Auth\User;

/**
 * What this addon knows about a person, for the export and the deletion of
 * their account. Loaded only where statamic-accounts is installed.
 *
 * Nobody needs an account to buy a ticket, so the e-mail address is the link.
 */
class PersonalData implements ContributesPersonalData, ErasesPersonalData
{
    public function key(): string
    {
        return 'tickets';
    }

    public function label(): string
    {
        return __('tickets::cp.nav');
    }

    public function available(): bool
    {
        return Schema::hasTable('ticket_orders');
    }

    public function collect(User $user): array
    {
        // A refund that was started just now is not on its tickets yet.
        $this->orders($user)->pluck('payment_id')->each(fn ($paymentId) => app(Refunds::class)->closeDoor($paymentId));

        return ['orders' => $this->orders($user)->with('sale.occurrence', 'tickets.type')->get()->map(fn (Order $order) => [
            'number' => $order->number(),
            'name' => $order->name,
            'email' => $order->email,
            'event' => $order->sale->title(),
            'starts_at' => $order->sale->occurrence->starts_at->toIso8601String(),
            'event_status' => $order->sale->occurrence->status->value,
            'status' => $order->status->value,
            'total' => $order->total(),
            'ordered_at' => $order->created_at?->toIso8601String(),
            'tickets' => $order->tickets->map(fn (Ticket $ticket) => [
                'type' => $ticket->type->name,
                'status' => $ticket->status->value,
                'refund_requested_at' => $ticket->refund_requested_at?->toIso8601String(),
                'checked_in_at' => $ticket->checked_in_at?->toIso8601String(),
            ])->all(),
        ])->all()];
    }

    public function blockers(User $user, string $audience = 'customer'): array
    {
        return [];
    }

    public function erase(User $user): ErasureResult
    {
        // The tickets stay valid. Their codes open the door without a name.
        return new ErasureResult($this->key(), anonymized: ['orders' => Order::forget($this->orders($user))]);
    }

    /** @return Builder<Order> */
    private function orders(User $user): Builder
    {
        return Order::query()->whereRaw('lower(email) = ?', [mb_strtolower((string) $user->email())]);
    }
}
