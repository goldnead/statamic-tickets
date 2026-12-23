<?php

namespace Goldnead\Tickets\Listeners;

use Goldnead\Events\Events\OccurrenceCancelled;
use Goldnead\Events\Events\OccurrenceRescheduled;
use Goldnead\Events\Models\Occurrence;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Jobs\SendNotice;
use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;

/** Tells everybody with a ticket when their date is called off or moved. */
class FollowDates
{
    /**
     * The sale stops by itself, because it asks the date. The money does not go
     * back by itself: that is one button on the sale's screen, and a person
     * presses it.
     */
    public function handleCancelled(OccurrenceCancelled $event): void
    {
        // Whoever is paying right now: the next sweep closes the payment.
        Order::query()->whereIn('sale_id', $this->sales($event->occurrence))->where('status', OrderStatus::Held->value)
            ->update(['expires_at' => Order::now()]);

        $this->tell($event->occurrence, 'called_off');
    }

    public function handleRescheduled(OccurrenceRescheduled $event): void
    {
        // Correcting the time of last week's concert is nobody's news.
        if ($event->occurrence->starts_at->isPast() || $event->occurrence->starts_at->equalTo($event->previousStartsAt)) {
            return;
        }

        $this->tell($event->occurrence, 'moved', ['previous' => $event->previousStartsAt->toIso8601String()]);
    }

    /** @param array<string, string> $data */
    private function tell(Occurrence $date, string $kind, array $data = []): void
    {
        Order::query()->whereIn('sale_id', $this->sales($date))
            ->whereNotNull('email')
            ->whereHas('tickets', fn ($query) => $query->where('status', TicketStatus::Valid->value))
            ->eachById(fn (Order $order) => SendNotice::dispatch($order->id, $kind, null, $data));
    }

    /** @return list<int> */
    private function sales(Occurrence $date): array
    {
        return Sale::query()->withoutGlobalScopes()->where('occurrence_id', $date->getKey())->pluck('id')->all();
    }
}
