<?php

namespace Goldnead\Tickets\Support;

use Goldnead\BrandContext\Contracts\ProvidesSettings;

/**
 * The part of `config/tickets.php` somebody without access to the files may
 * change, on the settings screen all addons of the suite share.
 *
 * `route_prefix` is missing on purpose: routes are registered before saved
 * settings are read, so a change there would look saved and do nothing.
 */
class Settings implements ProvidesSettings
{
    public static function settingsNamespace(): string
    {
        return 'tickets';
    }

    public static function settingsConfigPath(): string
    {
        return 'tickets';
    }

    public static function settingsPermission(): string
    {
        return 'manage tickets settings';
    }

    public static function settingsTitle(): string
    {
        return (string) __('tickets::cp.nav');
    }

    /** @return array{string, string} */
    public static function settingsNavParent(): array
    {
        return ['Content', (string) __('tickets::cp.nav')];
    }

    public static function settingsGroups(): array
    {
        return [
            [
                'title' => __('tickets::settings.sale'),
                'fields' => [
                    self::field('hold_minutes', 'integer', ['min' => 5, 'max' => 120]),
                    self::field('hold_max_hours', 'integer', ['min' => 1, 'max' => 720]),
                    self::field('max_per_order', 'integer', ['min' => 1, 'max' => 100]),
                ],
            ],
            [
                'title' => __('tickets::settings.legal'),
                'fields' => [
                    self::field('terms_url', 'string', ['nullable' => true]),
                    self::field('privacy_url', 'string', ['nullable' => true]),
                    self::field('retention_days', 'integer', ['min' => 0, 'max' => 3650]),
                ],
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function field(string $key, string $type, array $extra = []): array
    {
        return $extra + [
            'key' => $key,
            'type' => $type,
            'label' => __("tickets::settings.{$key}.label"),
            'description' => __("tickets::settings.{$key}.description"),
            'nullable' => false,
        ];
    }
}
