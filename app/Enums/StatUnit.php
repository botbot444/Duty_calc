<?php

namespace App\Enums;

/**
 * The tariff line's statistical unit. The trader gives quantity in this unit,
 * so the engine never converts units.
 */
enum StatUnit: string
{
    case Kilogram = 'kg';
    case Unit = 'u';
    case Litre = 'l';
    // As printed in the ZRA tariff book: ores and scrap by the tonne, timber by the
    // cubic metre, precious metals by the gram.
    case Tonne = 't';
    case CubicMetre = 'm3';
    case Gram = 'g';

    public function label(): string
    {
        return match ($this) {
            self::Kilogram => 'kilograms',
            self::Unit => 'units (pieces)',
            self::Litre => 'litres',
            self::Tonne => 'tonnes',
            self::CubicMetre => 'cubic metres',
            self::Gram => 'grams',
        };
    }
}
