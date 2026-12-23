<?php

namespace Goldnead\Tickets\Support;

use Goldnead\Tickets\Exceptions\SoldOut;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The only place that counts seats.
 *
 * Taking is one UPDATE that checks and counts in the same step, so the database
 * decides who gets the last seat. Two buyers at once cannot both read "one
 * left": the second UPDATE waits for the first, looks again and changes
 * nothing. That holds on MySQL, Postgres and SQLite, at any isolation level.
 *
 * Always the sale first and then its types by id. One order for everybody means
 * two purchases never wait for each other in a circle.
 */
class Seats
{
    /**
     * Makes everybody else who wants seats of this sale wait for the end of the
     * transaction.
     *
     * For whoever gives seats back: they lock tickets first and count later,
     * a buyer does it the other way round, and on MySQL the two would wait for
     * each other.
     */
    public function hold(int $saleId): void
    {
        DB::table('ticket_sales')->where('id', $saleId)->lockForUpdate()->value('id');
    }

    /**
     * Takes all of them or none.
     *
     * @param  array<int, int>  $quantities  type id => number
     *
     * @throws SoldOut
     */
    public function take(int $saleId, array $quantities): void
    {
        ksort($quantities);

        // A savepoint when a transaction is already open, so a caller that
        // catches SoldOut does not keep half of it.
        DB::transaction(function () use ($saleId, $quantities): void {
            $all = array_sum($quantities);

            $this->mustChange(DB::table('ticket_sales')->where('id', $saleId)
                ->whereRaw('taken + ? <= capacity', [$all])
                ->increment('taken', $all));

            foreach ($quantities as $typeId => $quantity) {
                $this->mustChange(DB::table('ticket_types')->where('id', $typeId)->where('sale_id', $saleId)
                    ->where(fn ($query) => $query->whereNull('quota')->orWhereRaw('taken + ? <= quota', [$quantity]))
                    ->increment('taken', $quantity));
            }
        });
    }

    /**
     * Puts seats back on sale. The caller makes sure it happens once.
     *
     * @param  array<int, int>  $quantities  type id => number
     */
    public function give(int $saleId, array $quantities): void
    {
        ksort($quantities);

        DB::transaction(function () use ($saleId, $quantities): void {
            $all = array_sum($quantities);
            $changed = DB::table('ticket_sales')->where('id', $saleId)->where('taken', '>=', $all)->decrement('taken', $all);

            foreach ($quantities as $typeId => $quantity) {
                $changed += DB::table('ticket_types')->where('id', $typeId)->where('taken', '>=', $quantity)->decrement('taken', $quantity);
            }

            // Fewer taken than given back: a seat was counted twice somewhere.
            // Going on would let the hall fill past its last seat.
            if ($changed !== count($quantities) + 1) {
                throw new RuntimeException("statamic-tickets: seats of sale {$saleId} do not add up; nothing was given back.");
            }
        });
    }

    private function mustChange(int $rows): void
    {
        if ($rows !== 1) {
            throw new SoldOut;
        }
    }
}
