<?php
namespace NPS\Core;

if (!defined('ABSPATH')) exit;

/**
 * Shared condition vocabulary for all singles games.
 * The taxonomy and term slugs are storage identifiers, not display labels.
 */
final class Condition
{
    public const ATTRIBUTE = 'condition';
    public const TAXONOMY = 'pa_condition';
    public const DEFAULT = 'nm';

    private const LABELS = [
        'nm' => 'Near Mint',
        'ex' => 'Excellent',
        'gd' => 'Good',
        'lp' => 'Light Played',
        'pl' => 'Played',
        'po' => 'Poor',
    ];

    private function __construct() {}

    /** @return array<string,string> best to worst, slug => label */
    public static function labels(): array
    {
        return self::LABELS;
    }

    /** Normalize UI/import input. Unknown or empty input must not become NM. */
    public static function normalize(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (isset(self::LABELS[$value])) return $value;
        foreach (self::LABELS as $slug => $label) {
            if (strtolower($label) === $value) return $slug;
        }
        return null;
    }

    public static function isSlug(string $value): bool
    {
        return isset(self::LABELS[$value]);
    }

    public static function label(string $slug): ?string
    {
        return self::LABELS[$slug] ?? null;
    }

    /** Definition for explicit provisioning by the future migration module. */
    public static function attributeDefinition(): array
    {
        return [
            'name' => 'Stand',
            'slug' => self::ATTRIBUTE,
            'type' => 'select',
            'order_by' => 'menu_order',
            'has_archives' => false,
        ];
    }
}
