<?php

namespace Goldnead\Tickets\Tags;

use Goldnead\Events\Models\Occurrence;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\TicketType;
use Illuminate\Support\Str;
use Statamic\Tags\Tags;

class Tickets extends Tags
{
    protected static $handle = 'tickets';

    /**
     * The sale of one date: `{{ tickets :occurrence="id" }} … {{ /tickets }}`.
     *
     * `occurrence` is the id `{{ events:occurrences }}` hands out. Without a
     * sale the pair renders with `no_results`.
     *
     * The numbers are those of this moment. On a statically cached page they
     * are those of the moment it was cached; `{{ nocache }}` around the tag
     * keeps them fresh.
     *
     * @return array<string, mixed>
     */
    public function index(): array
    {
        $date = (string) $this->params->get('occurrence', '');
        // Postgres throws when it is asked for a uuid that is none.
        $sale = ! Str::isUuid($date) ? null : Sale::query()->withoutGlobalScopes()->with('occurrence', 'types', 'seller')
            ->whereIn('occurrence_id', Occurrence::query()->where('uuid', $date)->select('id'))->first();

        if ($sale === null) {
            return ['no_results' => true];
        }

        $types = $sale->types->each->setRelation('sale', $sale)->where('is_active', true);

        return [
            'url' => $sale->url(),
            'on_sale' => $sale->isOnSale(),
            'sold_out' => $sale->free() === 0,
            'free' => $sale->free(),
            'capacity' => $sale->capacity,
            'seller' => $sale->seller->name,
            'types' => $types->map(fn (TicketType $type) => [
                'name' => $type->name,
                'description' => $type->description,
                'price' => $type->price(),
                'price_cent' => $type->price_cent,
                'on_sale' => $sale->isOnSale() && $type->isOnSale(),
                'free' => $type->free(),
                'sold_out' => $type->free() === 0,
            ])->values()->all(),
        ];
    }
}
