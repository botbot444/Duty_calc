<?php

namespace Database\Seeders;

use App\Services\TariffData\TariffCsvImporter;
use Illuminate\Database\Seeder;

/**
 * Loads everyday goods under the names traders type ("toothpaste", "soap"), with search words
 * (database/data/extracted/everyday-goods-2026-01). Most share a tariff line loaded by
 * ExtractedTariffSeeder, so run it after that one. On an existing database run it once:
 * `php artisan db:seed --class=EverydayGoodsSeeder`.
 */
class EverydayGoodsSeeder extends Seeder
{
    public const FOLDER = 'everyday-goods-2026-01';

    public function run(TariffCsvImporter $importer): void
    {
        $this->command?->line('  '.self::FOLDER);
        foreach ($importer->importDirectory(database_path('data/extracted/'.self::FOLDER)) as $file => $count) {
            $this->command?->line(sprintf('    %-22s %d rows', $file, $count));
        }
    }
}
