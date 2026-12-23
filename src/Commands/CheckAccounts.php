<?php

namespace Goldnead\Tickets\Commands;

use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\MollieConnect;
use Illuminate\Console\Command;
use Statamic\Console\RunsInPlease;
use Throwable;

class CheckAccounts extends Command
{
    use RunsInPlease;

    protected $signature = 'tickets:accounts';

    protected $description = 'Asks Mollie whether the sellers with an account of their own can be paid';

    public function handle(MollieConnect $connect): int
    {
        Seller::query()->withoutGlobalScopes()->whereNotNull('mollie')->eachById(function (Seller $seller) use ($connect): void {
            try {
                $connect->check($seller);
            } catch (Throwable $e) {
                // One seller's trouble is not the next one's.
                report($e);
            }

            $this->components->twoColumnDetail($seller->name, $seller->fresh()?->accountState());
        });

        return self::SUCCESS;
    }
}
