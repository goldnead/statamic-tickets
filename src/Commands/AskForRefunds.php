<?php

namespace Goldnead\Tickets\Commands;

use Goldnead\Tickets\Refunds;
use Illuminate\Console\Command;
use Statamic\Console\RunsInPlease;

class AskForRefunds extends Command
{
    use RunsInPlease;

    protected $signature = 'tickets:refunds';

    protected $description = 'Asks the payment provider what became of refunds that are still open';

    public function handle(Refunds $refunds): int
    {
        $this->components->info("Refunds asked about: {$refunds->ask()}");

        return self::SUCCESS;
    }
}
