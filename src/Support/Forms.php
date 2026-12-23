<?php

namespace Goldnead\Tickets\Support;

use Carbon\CarbonImmutable;
use Goldnead\Events\Models\Occurrence;
use Goldnead\StatamicPayments\Support\Money;
use Goldnead\Tickets\Models\Sale;
use Goldnead\Tickets\Models\Seller;
use Goldnead\Tickets\Models\TicketType;
use Goldnead\Tickets\MollieConnect;
use Goldnead\Tickets\Sales;
use Illuminate\Support\Arr;
use Statamic\Facades\Blueprint;
use Statamic\Fields\Blueprint as BlueprintInstance;

/** The two Control Panel forms: their fields, and the way from a field to a column and back. */
class Forms
{
    public static function sale(?Sale $sale = null): BlueprintInstance
    {
        return self::blueprint([
            self::section(__('tickets::cp.section_sale'), array_filter([
                // Fixed once it exists: the orders are for this evening.
                'occurrence_id' => $sale ? null : ['type' => 'select', 'options' => self::dates(), 'searchable' => true, 'validate' => ['required']],
                'seller_id' => [
                    'type' => 'select',
                    'options' => Seller::query()->orderBy('name')->pluck('name', 'id')->all(),
                    'validate' => ['required'],
                    'width' => 50,
                ],
                'capacity' => ['type' => 'integer', 'validate' => ['required', 'integer', 'min:1', 'max:1000000'], 'width' => 50, 'instructions' => true],
                'is_open' => ['type' => 'toggle', 'width' => 50, 'instructions' => true],
                'max_per_order' => [
                    'type' => 'integer', 'validate' => ['nullable', 'integer', 'min:1', 'max:1000'], 'width' => 50,
                    'instructions' => __('tickets::cp.field.max_per_order_instructions', ['count' => (int) config('tickets.max_per_order', 10)]),
                ],
                'note' => ['type' => 'textarea', 'validate' => ['nullable', 'max:2000'], 'instructions' => true],
            ])),
            self::section(__('tickets::cp.section_types'), [
                'types' => [
                    'type' => 'grid',
                    'mode' => 'stacked',
                    'min_rows' => 1,
                    'add_row' => __('tickets::cp.add_type'),
                    'instructions' => true,
                    'validate' => ['required', 'array', 'min:1'],
                    'fields' => self::fields([
                        'name' => ['type' => 'text', 'validate' => ['required', 'max:100'], 'width' => 50],
                        'price' => [
                            'type' => 'text', 'append' => Money::symbol(Quote::currency()), 'width' => 25,
                            'validate' => ['required', 'regex:/^\d{1,5}([.,]\d{1,2})?$/'], 'instructions' => true,
                        ],
                        'quota' => ['type' => 'integer', 'validate' => ['nullable', 'integer', 'min:0', 'max:1000000'], 'width' => 25, 'instructions' => true],
                        'description' => ['type' => 'text', 'validate' => ['nullable', 'max:255'], 'instructions' => true],
                        'available_from' => ['type' => 'date', 'time_enabled' => true, 'width' => 33],
                        'available_until' => ['type' => 'date', 'time_enabled' => true, 'width' => 33],
                        'is_active' => ['type' => 'toggle', 'default' => true, 'width' => 33],
                    ]),
                ],
            ]),
        ]);
    }

    public static function seller(): BlueprintInstance
    {
        return self::blueprint([
            self::section(__('tickets::cp.section_seller'), [
                'name' => ['type' => 'text', 'validate' => ['required', 'max:191'], 'instructions' => true],
                'address' => ['type' => 'textarea', 'validate' => ['required', 'max:1000'], 'instructions' => true],
                'email' => ['type' => 'text', 'input_type' => 'email', 'validate' => ['required', 'email', 'max:191'], 'width' => 50, 'instructions' => true],
                'phone' => ['type' => 'text', 'validate' => ['nullable', 'max:64'], 'width' => 50],
                'tax_note' => ['type' => 'text', 'validate' => ['nullable', 'max:255'], 'instructions' => true],
                'uses_site_account' => ['type' => 'toggle', 'instructions' => app(MollieConnect::class)->isAvailable()
                    ? __('tickets::cp.field.uses_site_account_or_connect') : true],
            ]),
        ]);
    }

    /** @return array<string, mixed> */
    public static function saleValues(Sale $sale): array
    {
        return $sale->only('seller_id', 'capacity', 'is_open', 'max_per_order', 'note') + [
            'types' => $sale->types->map(fn (TicketType $type) => [
                // The grid carries a row's id through the form untouched.
                'id' => $type->uuid,
                'name' => $type->name,
                'description' => $type->description,
                'price' => str_replace('.', ',', Money::format($type->price_cent, Quote::currency())),
                'quota' => $type->quota,
                'available_from' => self::toField($type->available_from?->toImmutable()),
                'available_until' => self::toField($type->available_until?->toImmutable()),
                'is_active' => $type->is_active,
            ])->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $values  as the form returns them
     * @return array{array<string, mixed>, list<array<string, mixed>>} what {@see Sales::save()} takes
     */
    public static function saleAttributes(array $values): array
    {
        $attributes = [
            'seller_id' => (int) Arr::first(Arr::wrap($values['seller_id'])),
            'capacity' => (int) $values['capacity'],
            'is_open' => (bool) ($values['is_open'] ?? false),
            'max_per_order' => $values['max_per_order'] ?? null,
            'note' => $values['note'] ?? null,
        ];

        if (isset($values['occurrence_id'])) {
            $attributes['occurrence_id'] = (int) Arr::first(Arr::wrap($values['occurrence_id']));
        }

        return [$attributes, array_values(array_map(fn (array $row) => [
            'uuid' => $row['id'] ?? null,
            'name' => $row['name'],
            'description' => $row['description'] ?? null,
            'price_cent' => Money::toMinorUnits(str_replace(',', '.', (string) $row['price']), Quote::currency()),
            'quota' => $row['quota'] ?? null,
            'available_from' => self::fromField($row['available_from'] ?? null),
            'available_until' => self::fromField($row['available_until'] ?? null),
            'is_active' => (bool) ($row['is_active'] ?? false),
        ], $values['types'] ?? []))];
    }

    /** @return array<int, string> the dates still to come that have no sale yet */
    private static function dates(): array
    {
        return Occurrence::query()->with('event')->scheduled()->upcoming()
            ->whereNotIn('id', Sale::query()->withoutGlobalScopes()->select('occurrence_id'))
            ->orderBy('starts_at')->limit(500)->get()
            ->mapWithKeys(fn (Occurrence $date) => [$date->id => $date->localStart()->format('d.m.Y H:i').' · '.$date->event?->title])
            ->all();
    }

    /** The date field reads and writes the clock of `app.timezone`, whatever it shows. */
    private static function toField(?CarbonImmutable $at): ?string
    {
        return $at?->setTimezone(config('app.timezone'))->format('Y-m-d H:i');
    }

    private static function fromField(mixed $value): ?CarbonImmutable
    {
        return blank($value) ? null : CarbonImmutable::parse((string) $value, config('app.timezone'))->utc();
    }

    /** @param list<array<string, mixed>> $sections */
    private static function blueprint(array $sections): BlueprintInstance
    {
        return Blueprint::make()->setContents(['tabs' => ['main' => ['sections' => $sections]]]);
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private static function section(string $title, array $fields): array
    {
        return ['display' => $title, 'fields' => self::fields($fields)];
    }

    /**
     * Adds what every field has: a label, and an explanation where it says so.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return list<array{handle: string, field: array<string, mixed>}>
     */
    private static function fields(array $fields): array
    {
        return array_map(fn (string $handle, array $field) => ['handle' => $handle, 'field' => array_merge(
            ['display' => __("tickets::cp.field.{$handle}")],
            $field,
            ($field['instructions'] ?? null) === true ? ['instructions' => __("tickets::cp.field.{$handle}_instructions")] : [],
        )], array_keys($fields), $fields);
    }
}
