<?php

namespace Database\Seeders;

use App\Enums\TaxType;
use App\Models\CalculationBreakdown;
use App\Models\TariffRule;
use App\Services\TariffData\TariffCsvImporter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Adds surtax to the everyday goods that have it (database/data/extracted/surtax-2026-01), and counts
 * it in the value VAT is charged on. Run after EverydayGoodsSeeder; on an existing database run it
 * once: `php artisan db:seed --class=SurtaxSeeder`.
 *
 * A VAT rule already used in an estimate is not edited: it ends yesterday and a new one starts today.
 */
class SurtaxSeeder extends Seeder
{
    public const FOLDER = 'surtax-2026-01';

    public function run(TariffCsvImporter $importer): void
    {
        DB::transaction(function () use ($importer) {
            $counts = $importer->importDirectory(database_path('data/extracted/'.static::FOLDER));
            $today = now()->toImmutable()->startOfDay();

            $lines = TariffRule::where('tax_type', TaxType::Surtax->value)->pluck('tariff_line_id');
            $vatRules = TariffRule::whereIn('tariff_line_id', $lines)->where('tax_type', TaxType::Vat->value)
                ->forOrigin(null)->inForce($today)->get();

            foreach ($vatRules as $vat) {
                if (in_array(TaxType::Surtax->value, $vat->base_components, true)) {
                    continue;
                }
                $base = [...$vat->base_components, TaxType::Surtax->value];

                if (! CalculationBreakdown::where('tariff_rule_id', $vat->id)->exists()) {
                    $vat->update(['base_components' => $base]);

                    continue;
                }
                if ($vat->effective_from->gte($today)) {
                    throw new RuntimeException("VAT rule {$vat->id} starts today and is already used in an estimate; run this seeder tomorrow.");
                }
                $new = $vat->replicate(['origin_key'])->fill(['base_components' => $base, 'effective_from' => $today->toDateString()]);
                $vat->update(['effective_to' => $today->subDay()->toDateString()]);
                $new->save();
            }

            $this->command?->line('  '.static::FOLDER);
            $this->command?->line(sprintf('    %-22s %d rows', 'tariff_rules.csv', $counts['tariff_rules.csv']));
        });
    }
}
