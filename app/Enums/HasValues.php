<?php

namespace App\Enums;

/**
 * Helpers shared by the marketplace enums.
 */
trait HasValues
{
    /** @return string[] */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return array<int, array{value: string, label: string}> */
    public static function options(): array
    {
        return array_map(
            fn (self $case) => ['value' => $case->value, 'label' => ucwords($case->value)],
            self::cases()
        );
    }
}
