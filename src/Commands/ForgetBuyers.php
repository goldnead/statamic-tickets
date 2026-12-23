<?php

namespace Goldnead\Tickets\Commands;

use Goldnead\Tickets\Enums\OrderStatus;
use Goldnead\Tickets\Models\Order;
use Illuminate\Console\Command;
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
            ->whereHas('sale.occurrence', fn ($query) => $query
                ->whereRaw('coalesce(ends_at, starts_at) < ?', [Order::now()->subDays($days)->toDateTimeString()])));

        $this->components->info("Orders without a name now: {$forgotten}");

        return self::SUCCESS;
    }
}
