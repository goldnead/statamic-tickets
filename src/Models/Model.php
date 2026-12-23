<?php

namespace Goldnead\Tickets\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model as Eloquent;
use Illuminate\Support\Carbon;

/**
 * Every date column of this addon is UTC on disk.
 *
 * Laravel writes a date in whatever zone the object has and reads it back in
 * the application's. A presale entered as 10:00 in Berlin would open at 10:00
 * UTC, and a reservation made in the night the clocks go back would end an
 * hour off. Statamic-events stores UTC as well, so the two compare directly.
 *
 * Listeners in `booted()` are written with braces. An arrow function returns its
 * value, and Eloquent asks no further listener once one has answered.
 *
 * Queries that compare dates need {@see self::now()}: the query builder writes
 * a date the way it is and does not come through here.
 */
abstract class Model extends Eloquent
{
    protected $guarded = [];

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public function fromDateTime($value): ?string
    {
        return empty($value) ? null : $this->asDateTime($value)->utc()->format('Y-m-d H:i:s');
    }

    protected function asDateTime($value): CarbonInterface
    {
        // A string is what the database hands over, and that is UTC.
        return is_string($value) ? Carbon::parse($value, 'UTC') : parent::asDateTime($value)->copy();
    }
}
