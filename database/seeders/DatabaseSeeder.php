<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database: the base data and starter products, the tariff-book
     * export and import data, and the admin account (AdminUserSeeder; not in production).
     */
    public function run(): void
    {
        $this->call(SampleTariffSeeder::class);
        $this->call(VerifiedTariffSeeder::class);
        $this->call(AdminUserSeeder::class);
    }
}
