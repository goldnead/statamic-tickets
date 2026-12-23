<?php

namespace Goldnead\Tickets;

use Goldnead\Tickets\Models\Order;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Ticket;
use Goldnead\Tickets\Models\TicketType;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Sets up and changes the sale for a date. The Control Panel uses it, and so
 * does a site with screens of its own.
 */
class Sales
{
    /**
     * Saves a sale together with all its ticket types, in the given order.
     *
     * A type is recognised by its `uuid`. One that is missing from the list is
     * removed, unless somebody has ordered it.
     *
     * @param  array<string, mixed>  $attributes  occurrence_id, seller_id, capacity, max_per_order, is_open, note
     * @param  list<array<string, mixed>>  $types  uuid, name, description, price_cent, quota, available_from, available_until, is_active
     *
     * @throws ValidationException
     */
    public function save(Sale $sale, array $attributes, array $types): Sale
    {
        if ($types === []) {
            $this->refuse('types', 'needs_type');
        }

        try {
            DB::transaction(function () use ($sale, $attributes, $types): void {
                // Selling writes to this row first. Holding it means the counts
                // below do not move while they are compared.
                $taken = $sale->exists ? Sale::query()->withoutGlobalScopes()->whereKey($sale->id)->lockForUpdate()->value('taken') : 0;

                if ($attributes['capacity'] < $taken) {
                    $this->refuse('capacity', 'below_taken', ['count' => $taken]);
                }

                // `taken` is counted by Seats alone, never written from a form.
                $sale->fill(array_diff_key($attributes, ['taken' => 0]))->save();
                $this->saveTypes($sale, $types);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $this->refuse('occurrence_id', 'date_has_sale');
        }

        $sale->unsetRelations();

        // Wherever the site already prints a date's ticket link, the sale now
        // appears. A link somebody entered by hand stays.
        if (blank($sale->occurrence->tickets_url)) {
            $sale->occurrence->update(['tickets_url' => $sale->url()]);
        }

        return $sale;
    }

    /** @param list<array<string, mixed>> $types */
    private function saveTypes(Sale $sale, array $types): void
    {
        $known = $sale->types()->get()->keyBy('uuid');
        $hasAccount = $sale->seller()->firstOrFail()->gateway() !== null;

        foreach ($types as $position => $attributes) {
            $type = $known->pull($attributes['uuid'] ?? '') ?? new TicketType(['sale_id' => $sale->id]);

            if (isset($attributes['quota']) && $attributes['quota'] < $type->taken) {
                $this->refuse('types', 'type_below_taken', ['type' => $attributes['name'], 'count' => $type->taken]);
            }

            if ($attributes['price_cent'] > 0 && ! $hasAccount) {
                $this->refuse('types', 'no_account');
            }

            $type->fill(array_diff_key($attributes, ['uuid' => 0, 'taken' => 0, 'sale_id' => 0]) + ['sort_order' => $position])->save();
        }

        foreach ($known as $type) {
            if (Ticket::query()->where('type_id', $type->id)->exists()) {
                $this->refuse('types', 'type_in_use', ['type' => $type->name]);
            }

            $type->delete();
        }
    }

    /**
     * Deletes the sales of dates that are about to go, or refuses when anybody
     * has ordered.
     *
     * @param  list<int>  $occurrenceIds
     *
     * @throws ValidationException
     */
    public function letGo(array $occurrenceIds): void
    {
        DB::transaction(function () use ($occurrenceIds): void {
            $sales = Sale::query()->withoutGlobalScopes()->whereIn('occurrence_id', $occurrenceIds)->lockForUpdate()->get();

            if (Order::query()->whereIn('sale_id', $sales->modelKeys())->exists()) {
                $this->refuse('sale', 'has_orders');
            }

            foreach ($sales as $sale) {
                if ($sale->occurrence->tickets_url === $sale->url()) {
                    $sale->occurrence->update(['tickets_url' => null]);
                }

                $sale->delete();
            }
        }, 3);
    }

    /** @param array<string, scalar> $replace */
    private function refuse(string $field, string $reason, array $replace = []): never
    {
        throw ValidationException::withMessages([$field => __('tickets::cp.refused.'.$reason, $replace)]);
    }
}
