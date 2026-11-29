<?php

namespace Database\Seeders;

use App\Services\TariffData\TariffCsvImporter;
use Illuminate\Database\Seeder;

/**
 * Loads the base data in database/data/sample: the tariff sources, countries, routes, a SAMPLE USD rate
 * and the 8 starter products with their rates from the ZRA tariff book. Expects empty reference
 * tables: run `php artisan migrate:fresh --seed`.
 */
class SampleTariffSeeder extends Seeder
{
    public function run(TariffCsvImporter $importer): void
    {
        $counts = $importer->importDirectory(database_path('data/sample'));

        foreach ($counts as $file => $count) {
            $this->command?->line(sprintf('  %-22s %d rows', $file, $count));
        }
        $this->command?->warn('  Routes and the USD rate are SAMPLE values; tariff rates are from the book, not yet checked by a second person.');
    }
}
