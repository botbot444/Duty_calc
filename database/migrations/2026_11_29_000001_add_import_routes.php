<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Imports into Zambia become the default (2026-11-29). Brings a database that was seeded for
 * exports only up to date: Zambia can be a destination, DR Congo and Tanzania origins, and the
 * two import routes exist. Only touches data that is already there: on an empty database (a
 * fresh install or a test run) it does nothing, and the seeders or test fixtures add the rows.
 * Rates are not touched; import rates come from the CSV import.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! DB::table('countries')->where('iso2', 'ZM')->exists()) {
            return;
        }

        $now = now();
        DB::table('countries')->where('iso2', 'ZM')->update(['is_destination' => true, 'updated_at' => $now]);
        DB::table('countries')->where('iso2', 'CD')->update(['is_origin' => true, 'updated_at' => $now]);
        if (! DB::table('countries')->where('iso2', 'TZ')->exists()) {
            DB::table('countries')->insert(['iso2' => 'TZ', 'name' => 'Tanzania', 'is_origin' => true, 'is_destination' => false,
                'created_at' => $now, 'updated_at' => $now]);
        }

        foreach ([
            ['CD', 'Kasumbalesa', 'Import corridor from DR Congo (route to be confirmed)'],
            ['TZ', 'Nakonde', 'Import corridor from Tanzania (route to be confirmed)'],
        ] as [$origin, $border, $notes]) {
            $exists = DB::table('trade_routes')
                ->where(['origin_iso2' => $origin, 'destination_iso2' => 'ZM', 'border_post' => $border])->exists();
            if (! $exists && DB::table('countries')->where('iso2', $origin)->exists()) {
                DB::table('trade_routes')->insert(['origin_iso2' => $origin, 'destination_iso2' => 'ZM', 'border_post' => $border,
                    'supported' => true, 'notes' => $notes, 'created_at' => $now, 'updated_at' => $now]);
            }
        }
    }

    public function down(): void
    {
        // Saved estimates may point at these routes, so they are switched off rather than deleted.
        DB::table('trade_routes')->where('destination_iso2', 'ZM')->whereIn('border_post', ['Kasumbalesa', 'Nakonde'])
            ->update(['supported' => false, 'updated_at' => now()]);
    }
};
