<?php

namespace App\Enums;

enum TaxType: string
{
    case CustomsDuty = 'customs_duty';
    case Excise = 'excise';
    case Surtax = 'surtax';
    case Vat = 'vat';
    case ExportDuty = 'export_duty';

    /** English label; the frontend translates through __() later. */
    public function label(): string
    {
        return match ($this) {
            self::CustomsDuty => 'Customs duty',
            self::Excise => 'Excise duty',
            self::Surtax => 'Surtax',
            self::Vat => 'VAT',
            self::ExportDuty => 'Export duty',
        };
    }

    /**
     * The charges estimated in a direction (config dutycalc.charges), or in either direction when
     * none is given (admin pages). Rules of any other type on a tariff line are ignored.
     *
     * @return list<self>
     */
    public static function charged(?TradeDirection $direction = null): array
    {
        if ($direction !== null) {
            return $direction->charged();
        }

        $values = array_merge(...array_map(fn (TradeDirection $d) => config("dutycalc.charges.{$d->value}.charged", []), TradeDirection::cases()));

        return array_map(fn (string $t) => self::from($t), array_values(array_unique($values)));
    }
}
