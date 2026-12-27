<?php

namespace Goldnead\Tickets\Commands;

use Goldnead\Events\Enums\OccurrenceStatus;
use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Enums\TicketStatus;
use Goldnead\Tickets\Models\Order;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Statamic\Console\RunsInPlease;

class ForgetBuyers extends Command
{
    use RunsInPlease;

    protected $signature = 'tickets:forget';

    protected $description = 'Removes names and e-mail addresses from the orders of past dates';

    public function handle(): int
    {
        $days = (int) config('tickets.retention_days', 90);

        if ($days <= 0) {
            $this->components->info('Switched off: tickets.retention_days is 0.');

            return self::SUCCESS;
        }

        $forgotten = Order::forget(Order::query()
            // Somebody is still owed money here.
            ->where('status', '!=', OrderStatus::Overbooked->value)
            ->where(fn ($query) => $query->whereNull('problem')->orWhere('problem', 'not_told'))
            ->whereDoesntHave('tickets', fn ($query) => $query->whereNotNull('refund_requested_at'))
            // The date was called off, and nobody has refunded this one yet.
            ->where(fn ($query) => $query
                ->whereDoesntHave('sale.occurrence', fn ($query) => $query->where('status', OccurrenceStatus::Cancelled->value))
                ->orWhereDoesntHave('tickets', fn ($query) => $query->where('status', TicketStatus::Valid->value)
                    ->where('price_cent', '>', 0)->whereNull('cancel_reason')->whereNull('checked_in_at')))
            // Or will be, if this refund comes to nothing.
            ->where(fn ($query) => $query->whereNull('payment_id')
                ->orWhereNotIn('payment_id', DB::table('payment_refund_requests')->select('payment_id')))
            ->whereHas('sale.occurrence', fn ($query) => $query
                ->whereRaw('coalesce(ends_at, starts_at) < ?', [Order::now()->subDays($days)->toDateTimeString()])));

        $this->components->info("Orders without a name now: {$forgotten}");

        return self::SUCCESS;
    }
}
