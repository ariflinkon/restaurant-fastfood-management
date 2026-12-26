<?php

namespace App\Support;

use App\Exceptions\Refused;
use App\Models\Good;

/** Kilogram and gram, litre and millilitre, dozen and piece, and the sacks and tins of a good itself. */
class Units
{
    private const FACTORS = ['g' => ['g' => 1, 'kg' => 1000], 'ml' => ['ml' => 1, 'l' => 1000], 'pcs' => ['pcs' => 1, 'hali' => 4, 'dozen' => 12]];

    /** How many g, ml or pieces one of this unit is. */
    public static function factor(Good $good, string $unit): float
    {
        $own = collect($good->units ?? [])->firstWhere('name', $unit);
        $factor = $own['factor'] ?? self::FACTORS[$good->base][$unit] ?? null;
        if ($factor === null || $factor <= 0) {
            throw new Refused('UNIT', "\"{$good->name}\" এই এককে মাপা যায় না: $unit", "\"{$good->name}\" is not measured in $unit.");
        }

        return (float) $factor;
    }
}
