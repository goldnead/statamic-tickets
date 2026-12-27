<?php

namespace Goldnead\Tickets\Commands;

use Goldnead\Tickets\BoxOffice;
use Goldnead\Tickets\Refunds;
use Illuminate\Console\Command;
use Statamic\Console\RunsInPlease;

class ReleaseSeats extends Command
{
    use RunsInPlease;

    protected $signature = 'tickets:release';

    protected $description = 'Puts seats back on sale that were reserved and never paid for, and ends refunds that came to nothing';

    public function handle(BoxOffice $office, Refunds $refunds): int
    {
        $office->deliver();
        $refunds->recover();
        $this->components->info("Reservations ended: {$office->sweep()}");
        $refunds->follow();
        $this->components->info("Refunds that failed: {$refunds->reopen()}");

        return self::SUCCESS;
    }
}
