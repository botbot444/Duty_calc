<?php

namespace Database\Seeders;

use App\Services\TariffData\TariffCsvImporter;
use Illuminate\Database\Seeder;

/**
 * Loads the rest of the tariff book (database/data/extracted), after VerifiedTariffSeeder: one product
 * per tariff line not already in DutyCalc, with the rates that could be read safely. Machine-read
 * from the PDF and NOT checked by a person; the rows cite their own source so they are easy to find
 * and replace (see the folder's README).
 */
class ExtractedTariffSeeder extends Seeder
{
    public const FOLDERS = ['full-tariff-2026-01'];

    public function run(TariffCsvImporter $importer): void
    {
        foreach (self::FOLDERS as $folder) {
            $this->command?->line("  {$folder} (machine extract, not checked)");
            foreach ($importer->importDirectory(database_path("data/extracted/{$folder}")) as $file => $count) {
                $this->command?->line(sprintf('    %-22s %d rows', $file, $count));
            }
        }
    }
}
