<?php

namespace Goldnead\Tickets\Support;

use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Exceptions\OrderRefused;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\TicketType;

/**
 * What somebody wants, checked and priced on the server.
 *
 * Prices come from the ticket types, never from the request. `totalCent` is
 * what the order page shows above the button, and what the order costs.
 */
final class Quote
{
    /** @param list<array{type: TicketType, quantity: int}> $lines */
    private function __construct(
        public readonly Sale $sale,
        public readonly array $lines,
        public readonly int $count,
        public readonly int $totalCent,
    ) {}

    /**
     * @param  array<mixed>  $wanted  type uuid => number, straight from the browser
     *
     * @throws OrderRefused
     */
    public static function for(Sale $sale, array $wanted): self
    {
        if (! $sale->isOnSale()) {
            throw OrderRefused::because('closed');
        }

        $types = $sale->types->each->setRelation('sale', $sale)->keyBy('uuid');
        $lines = [];

        foreach ($wanted as $uuid => $quantity) {
            $quantity = filter_var($quantity, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 1000]]);

            if ($quantity === false) {
                throw OrderRefused::because('quantity');
            }

            if ($quantity === 0) {
                continue;
            }

            $type = $types->get($uuid);

            if ($type === null || ! $type->isOnSale()) {
                throw OrderRefused::because('type');
            }

            // A sentence with a number helps more than "sold out". Whether the
            // seats are really there is decided by Seats, a moment later.
            if ($type->free() < $quantity) {
                throw $type->free() === 0
                    ? OrderRefused::because('type_sold_out', ['type' => $type->name])
                    : OrderRefused::because('type_left', ['type' => $type->name, 'count' => $type->free()]);
            }

            $lines[] = ['type' => $type, 'quantity' => $quantity];
        }

        $count = array_sum(array_column($lines, 'quantity'));

        if ($count === 0) {
            throw OrderRefused::because('empty');
        }

        if ($count > $sale->maxPerOrder()) {
            throw OrderRefused::because('too_many', ['max' => $sale->maxPerOrder()]);
        }

        if ($count > $sale->free()) {
            throw $sale->free() === 0
                ? OrderRefused::because('sold_out')
                : OrderRefused::because('left', ['count' => $sale->free()]);
        }

        return new self($sale, $lines, $count, array_sum(array_map(
            fn (array $line) => $line['type']->price_cent * $line['quantity'], $lines,
        )));
    }

    public function total(): string
    {
        return $this->totalCent === 0 ? __('tickets::public.free') : Money::display($this->totalCent, self::currency());
    }

    /** @param array{type: TicketType, quantity: int} $line */
    public function lineTotal(array $line): string
    {
        $cent = $line['type']->price_cent * $line['quantity'];

        return $cent === 0 ? __('tickets::public.free') : Money::display($cent, self::currency());
    }

    /** @return array<int, int> type id => number */
    public function quantities(): array
    {
        return array_column(array_map(fn (array $line) => ['id' => $line['type']->id, 'quantity' => $line['quantity']], $this->lines), 'quantity', 'id');
    }

    /** @return array<string, int> the same selection as a query string for the order page */
    public function query(): array
    {
        return array_column(array_map(fn (array $line) => ['uuid' => $line['type']->uuid, 'quantity' => $line['quantity']], $this->lines), 'quantity', 'uuid');
    }

    /**
     * A fingerprint of everything the order page says: from whom, for which
     * evening, which tickets, and for how much. Whoever presses the button
     * agrees to that, and to nothing that has changed since.
     *
     * The values and not the finished sentences, because those depend on the language.
     */
    public function seen(): string
    {
        $date = $this->sale->occurrence;

        return hash('sha256', json_encode([
            $this->sale->seller->only('id', 'name', 'address', 'email', 'phone', 'tax_note'),
            $this->sale->title(), $this->sale->note,
            $date->starts_at->getTimestamp(), $date->effectiveTimezone(), $date->all_day, $date->locationLine(),
            self::currency(),
            array_map(fn (array $line) => [$line['type']->only('uuid', 'name', 'description', 'price_cent'), $line['quantity']], $this->lines),
        ], JSON_THROW_ON_ERROR));
    }

    public static function currency(): string
    {
        return strtoupper((string) config('statamic-payments.currency', 'EUR'));
    }
}
