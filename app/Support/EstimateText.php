<?php

namespace App\Support;

use App\Enums\TaxType;

/**
 * Translates the engine's assumptions and "what is missing" messages for the result page.
 *
 * The engine writes them in English with the values filled in, and they are saved with the
 * estimate like that. The language files hold them with placeholders (":currency 1 = ZMW :rate"),
 * so the template is found first, then its translation is filled with the same values. This
 * also works for estimates saved earlier. A message with no template or no translation is
 * shown in English, unchanged.
 *
 * A new engine message with values in it needs its template here (EstimateTextTest).
 */
final class EstimateText
{
    /** More specific templates come before the ones they could be mistaken for. */
    public const TEMPLATES = [
        'Converted at :currency 1 = ZMW :rate (:source, from :date).',
        ':currency amounts are converted from ZMW at :currency 1 = ZMW :rate (:source, from :date).',
        'No :currency rate is in force today: amounts are shown in ZMW only.',
        'No exchange rate for :currency is in force on :date. Enter the values in ZMW instead.',
        'Only charges in :home are shown. Charges in :other are not included.',
        'Charged on the :parts, converted to ZMW.',
        'We do not have the product :id in our catalogue.',
        ':name (:id) is no longer supported.',
        'The tariff line for :name (HS :hs) is not valid on :date.',
        'The route :origin to :destination via :border is not supported yet.',
        'The route :origin to :destination does not cross the border we estimate charges for.',
        'No tax rates are in force for :name (HS :hs) on :date.',
        'The :tax rate ended on :date and no new rate is in force for HS :hs.',
        'No :tax rule in force for HS :hs on :date.',
        'The :tax rate for HS :hs is set in :currency; only ZMW amounts are supported.',
        'The :tax base needs :needed, but no :needed rate is charged before it for HS :hs.',
        'More than one :tax rate is in force for HS :hs; the tariff data needs fixing.',
        'Enter the quantity in :unit_label (:unit): the :tax is charged per :unit.',
        'The quantity in :unit_label (:unit) must be more than 0.',
    ];

    /** What a placeholder may hold; anything not listed is free text. */
    private const VALUES = [
        'currency' => '[A-Z]{3}',
        'rate' => '[\d.]+',
        'date' => '\d{4}-\d{2}-\d{2}',
        'hs' => '\d+',
        'id' => '[^()\s]+',
        'unit' => '[a-z0-9]+',
    ];

    public static function translate(string $message): string
    {
        // Messages with no values in them, such as the CIF one, are keys themselves.
        $whole = __($message);
        if ($whole !== $message) {
            return $whole;
        }

        foreach (self::TEMPLATES as $template) {
            if (preg_match(self::pattern($template), $message, $found)) {
                $values = array_filter($found, 'is_string', ARRAY_FILTER_USE_KEY);

                return __($template, self::translateValues($values));
            }
        }

        return $message;
    }

    private static function pattern(string $template): string
    {
        $seen = [];
        $parts = preg_split('/:([a-z_]+)/', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        $pattern = '';
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $pattern .= preg_quote($part, '/');
            } elseif (isset($seen[$part])) {
                $pattern .= "\\k<{$part}>";   // the same placeholder twice holds the same value
            } else {
                $seen[$part] = true;
                $pattern .= "(?<{$part}>".(self::VALUES[$part] ?? self::taxes($part) ?? '.+?').')';
            }
        }

        return "/^{$pattern}$/u";
    }

    private static function taxes(string $placeholder): ?string
    {
        return $placeholder === 'tax'
            ? implode('|', array_map(fn (TaxType $t) => preg_quote($t->label(), '/'), TaxType::cases()))
            : null;
    }

    /**
     * Names of charges, units and value parts have translations of their own.
     *
     * @param  array<string, string>  $values
     * @return array<string, string>
     */
    private static function translateValues(array $values): array
    {
        foreach (['tax', 'needed', 'unit_label', 'unit'] as $name) {
            if (isset($values[$name])) {
                $values[$name] = __($values[$name]);
            }
        }
        if (isset($values['parts'])) {
            $values['parts'] = implode(' + ', array_map(fn (string $p) => __($p), explode(' + ', $values['parts'])));
        }

        return $values;
    }
}
