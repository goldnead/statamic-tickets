<?php

namespace Goldnead\Tickets\Http\Controllers\Cp;

use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Illuminate\Support\Collection;
use Statamic\Http\Controllers\CP\ActionController;

/** The row menu and the bulk bar of the order listing. Everything but the lookup is core's. */
class OrderActionController extends ActionController
{
    /**
     * @param  array<int, int|string>|Collection<int, int|string>  $items
     * @return Collection<int, Order>
     */
    protected function getSelectedItems($items, $context)
    {
        $ids = collect($items)->unique();

        // An order has no brand of its own. It belongs to whoever may see its sale.
        $found = Order::query()->with('sale', 'tickets.type')->whereKey($ids->all())
            ->whereIn('sale_id', Sale::query()->select('id'))->get();

        // Core offers every action there is for an empty selection.
        abort_unless($found->isNotEmpty() && $found->count() === $ids->count(), 404);

        return $found;
    }
}
