<?php

namespace Database\Seeders;

/**
 * Surtax for the starter products and common import goods (database/data/extracted/surtax-common-goods-2026-01),
 * loaded the same way as SurtaxSeeder. Run after VerifiedTariffSeeder; on an existing database run it
 * once: `php artisan db:seed --class=CommonGoodsSurtaxSeeder`.
 */
class CommonGoodsSurtaxSeeder extends SurtaxSeeder
{
    public const FOLDER = 'surtax-common-goods-2026-01';
}
