<?php

namespace App\Enums;

use App\Models\TradeRoute;

/**
 * Which way goods cross the home country's border (config dutycalc.home_country). A route into
 * it is an import, a route out of it an export. Each direction charges its own tax types
 * (config dutycalc.charges), so one tariff line can carry import and export rules side by side.
 */
enum TradeDirection: string
{
    case Import = 'import';
    case Export = 'export';

    /** The direction the trader screens open on (config dutycalc.default_direction). */
    public static function default(): self
    {
        return self::from(config('dutycalc.default_direction', 'import'));
    }

    /** Null when the route neither starts nor ends in the home country. */
    public static function forRoute(TradeRoute $route): ?self
    {
        $home = config('dutycalc.home_country');

        return match ($home) {
            $route->destination_iso2 => self::Import,
            $route->origin_iso2 => self::Export,
            default => null,
        };
    }

    /** @return list<TaxType> the charges estimated in this direction */
    public function charged(): array
    {
        return array_map(fn (string $t) => TaxType::from($t), config("dutycalc.charges.{$this->value}.charged", []));
    }

    /** @return list<string> charges every supported line must have in force in this direction */
    public function required(): array
    {
        return config("dutycalc.charges.{$this->value}.required", []);
    }

    /** @return list<string> charges required in either direction (admin: what a line still needs) */
    public static function allRequired(): array
    {
        return array_values(array_unique(array_merge(...array_map(fn (self $d) => $d->required(), self::cases()))));
    }

    /** The direction that charges this tax type, if any. */
    public static function charging(TaxType $type): ?self
    {
        foreach (self::cases() as $direction) {
            if (in_array($type, $direction->charged(), true)) {
                return $direction;
            }
        }

        return null;
    }

    public function label(): string
    {
        return match ($this) {
            self::Import => 'Import',
            self::Export => 'Export',
        };
    }
}
