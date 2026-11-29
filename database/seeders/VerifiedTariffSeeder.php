<?php

namespace Database\Seeders;

use App\Services\TariffData\TariffCsvImporter;
use Illuminate\Database\Seeder;

/**
 * Loads the tariff-book data in database/data/verified, after SampleTariffSeeder (which adds the two
 * sources these folders cite): the Ninth Schedule export lines and products, then their import rates.
 * Taken from the book but not yet checked by a second person (see each folder's README).
 */
class VerifiedTariffSeeder extends Seeder
{
    /** In load order: the import rates attach to the export folder's tariff lines; the common goods stand alone. */
    public const FOLDERS = ['export-tariff-2026-01', 'import-tariff-2026-01', 'import-goods-2026-01'];

    public function run(TariffCsvImporter $importer): void
    {
        foreach (self::FOLDERS as $folder) {
            $this->command?->line("  {$folder}");
            foreach ($importer->importDirectory(database_path("data/verified/{$folder}")) as $file => $count) {
                $this->command?->line(sprintf('    %-22s %d rows', $file, $count));
            }
        }
    }
}
