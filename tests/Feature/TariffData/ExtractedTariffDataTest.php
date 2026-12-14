<?php

namespace Tests\Feature\TariffData;

use App\Models\CatalogueItem;
use App\Models\TariffLine;
use App\Models\TariffRule;
use App\Models\TariffSource;
use Database\Seeders\ExtractedTariffSeeder;
use Database\Seeders\SampleTariffSeeder;
use Database\Seeders\VerifiedTariffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rest of the tariff book (database/data/extracted/full-tariff-2026-01), machine-read and not checked:
 * it must load through the normal importer on top of the other data, cite a page for every value,
 * and never carry a rate that had to be guessed (CLAUDE.md rules 2 and 6).
 *
 * One test method: loading ~25,000 rows takes over a minute, so it is done once.
 */
class ExtractedTariffDataTest extends TestCase
{
    use RefreshDatabase;

    private const DIR = 'data/extracted/full-tariff-2026-01';

    private const SOURCE = 'ZRA Customs and Excise Tariff, January 2026 (machine extract, not checked)';

    private function rows(string $file): int
    {
        return count(file(database_path(self::DIR.'/'.$file), FILE_SKIP_EMPTY_LINES)) - 1;
    }

    public function test_the_rest_of_the_tariff_book_loads_safely(): void
    {
        $this->seed([SampleTariffSeeder::class, VerifiedTariffSeeder::class, ExtractedTariffSeeder::class]);

        // Every row loads, on top of the other data, without replacing or doubling a line.
        $source = TariffSource::where('name', self::SOURCE)->firstOrFail();
        $lines = TariffLine::where('tariff_source_id', $source->id)->pluck('id');
        $this->assertCount($this->rows('tariff_lines.csv'), $lines);
        $this->assertSame($this->rows('catalogue_items.csv'), CatalogueItem::where('id', 'like', 'CAT-________')->count());
        $this->assertSame(7 + 229 + 31 + $this->rows('tariff_lines.csv'), TariffLine::count());

        // Every value cites a page, and nothing that needed a footnote was guessed.
        $this->assertSame(0, TariffRule::whereNull('tariff_source_id')->orWhereNull('source_page')->orWhere('source_page', '<', 1)->count());
        $this->assertSame(0, TariffRule::whereIn('tariff_line_id', $lines)->where('method', 'compound')->count());

        // A line has either both required import charges or no rules at all (then estimates say `unsupported`).
        $withDuty = TariffRule::whereIn('tariff_line_id', $lines)->where('tax_type', 'customs_duty')->pluck('tariff_line_id')->sort()->values();
        $withVat = TariffRule::whereIn('tariff_line_id', $lines)->where('tax_type', 'vat')->pluck('tariff_line_id')->sort()->values();
        $this->assertEquals($withDuty, $withVat);
        $this->assertGreaterThan(5000, $withDuty->count());

        // Vehicle imports are out of scope.
        foreach (['8701', '8702', '8703', '8704', '8705', '8711'] as $heading) {
            $this->assertSame(0, TariffLine::whereIn('id', $lines)->where('hs_code', 'like', $heading.'%')->count(), "heading {$heading}");
        }

        // Laptops, which traders photographed and DutyCalc did not have: duty free, 16% VAT.
        $laptop = CatalogueItem::with('tariffLine.rules')->findOrFail('CAT-84713000');
        $this->assertStringContainsString('Portable automatic data processing machines', $laptop->display_name);
        $rates = $laptop->tariffLine->rules->mapWithKeys(fn (TariffRule $r) => [$r->tax_type->value => (string) $r->rate]);
        $this->assertEqualsCanonicalizing(['customs_duty', 'vat'], $rates->keys()->all());
        $this->assertSame(0, bccomp($rates['customs_duty'], '0', 4));
        $this->assertSame(0, bccomp($rates['vat'], '0.16', 4));
    }
}
