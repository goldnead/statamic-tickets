<?php

namespace Goldnead\Tickets\Commands;

use Goldnead\Tickets\BoxOffice;
use Illuminate\Console\Command;
use Statamic\Console\RunsInPlease;

class ReleaseSeats extends Command
{
    use RunsInPlease;

    protected $signature = 'tickets:release';

    protected $description = 'Puts seats back on sale that were reserved and never paid for';

    public function handle(BoxOffice $office): int
    {
        $this->components->info("Reservations ended: {$office->sweep()}");

        return self::SUCCESS;
    }
}
