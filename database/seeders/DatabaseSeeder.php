<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database: the base data and starter products, the tariff-book
     * export and import data, the rest of the tariff book (machine extract, not checked),
     * everyday goods with their search words, surtax on the named goods, and the admin account (AdminUserSeeder; not in production).
     */
    public function run(): void
    {
        $this->call(SampleTariffSeeder::class);
        $this->call(VerifiedTariffSeeder::class);
        $this->call(ExtractedTariffSeeder::class);
        $this->call(EverydayGoodsSeeder::class);
        $this->call(SurtaxSeeder::class);
        $this->call(CommonGoodsSurtaxSeeder::class);
        $this->call(AdminUserSeeder::class);
    }
}
