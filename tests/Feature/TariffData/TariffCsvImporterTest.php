<?php

namespace Tests\Feature\TariffData;

use App\Enums\RuleMethod;
use App\Models\CatalogueItem;
use App\Models\ExchangeRate;
use App\Models\ProductAlias;
use App\Models\TariffLine;
use App\Models\TariffRule;
use App\Models\TariffSource;
use App\Models\TradeRoute;
use App\Services\TariffData\TariffCsvImporter;
use App\Services\TariffData\TariffImportException;
use Database\Seeders\SampleTariffSeeder;
use Database\Seeders\VerifiedTariffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class TariffCsvImporterTest extends TestCase
{
    use RefreshDatabase;

    private const BOOK = 'ZRA Customs and Excise Tariff, January 2026';

    private const VAT_PAGE = 'ZRA website: Tax Information, Value Added Tax';

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('framework/testing/tariff-import-'.uniqid());
        File::copyDirectory(database_path('data/sample'), $this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function importer(): TariffCsvImporter
    {
        return $this->app->make(TariffCsvImporter::class);
    }

    private function appendRow(string $file, string $line): void
    {
        File::append("{$this->dir}/{$file}", $line."\n");
    }

    private function assertNothingSaved(): void
    {
        $this->assertSame(0, TariffSource::count());
        $this->assertSame(0, TariffLine::count());
        $this->assertSame(0, TariffRule::count());
        $this->assertSame(0, ExchangeRate::count());
    }

    public function test_the_sample_seeder_loads_every_file(): void
    {
        $this->seed(SampleTariffSeeder::class);

        $this->assertSame(2, TariffSource::count());   // the tariff book and ZRA's VAT page
        $this->assertSame(7, TariffLine::count());
        $this->assertSame(8, CatalogueItem::count());
        $this->assertSame(30, ProductAlias::count());
        $this->assertSame(22, TariffRule::count());   // per line: export duty, customs duty, VAT (+ excise on the soft drink)
        $this->assertSame(1, ExchangeRate::count());  // USD
        $this->assertSame(3, TradeRoute::supported()->count());   // imports via Kasumbalesa and Nakonde, exports via Kasumbalesa
    }

    public function test_every_starter_line_and_rule_cites_the_tariff_book_or_the_vat_page(): void
    {
        $this->seed(SampleTariffSeeder::class);

        $book = TariffSource::where('name', self::BOOK)->sole();
        $vat = TariffSource::where('name', self::VAT_PAGE)->sole();
        $this->assertSame(0, TariffLine::where('tariff_source_id', '!=', $book->id)->count());
        $this->assertSame(0, TariffRule::whereNotIn('tariff_source_id', [$book->id, $vat->id])->count());
        $this->assertSame(0, TariffRule::whereNull('source_page')->count());
        // The 16% rate is the only thing taken from the VAT page; exempt rice cites its book page.
        $this->assertSame(6, TariffRule::where('tariff_source_id', $vat->id)->where('rate', '0.16')->count());
    }

    public function test_the_starter_products_carry_the_book_rates_both_ways(): void
    {
        $this->seed(SampleTariffSeeder::class);

        $rule = fn (string $hs, string $type) => TariffRule::whereHas('tariffLine', fn ($q) => $q->where('hs_code', $hs))
            ->where('tax_type', $type)->sole();

        $this->assertEqualsCanonicalizing(['customs_duty', 'excise', 'vat', 'export_duty'],
            TariffRule::distinct()->pluck('tax_type')->map->value->all());
        // Every line can be estimated both ways: customs duty and VAT for imports, export duty for exports.
        foreach (['customs_duty', 'vat', 'export_duty'] as $type) {
            $this->assertSame(7, TariffRule::where('tax_type', $type)->count(), $type);
        }

        // Not in the Ninth Schedule: a sourced 0% export duty row, not a missing one.
        $this->assertSame('0.000000', $rule('61091000', 'export_duty')->rate);
        $this->assertSame(543, $rule('61091000', 'export_duty')->source_page);

        $this->assertSame('0.250000', $rule('61091000', 'customs_duty')->rate);           // page 318
        $this->assertSame('0.000000', $rule('10063000', 'vat')->rate, 'rice is VAT exempt');
        $this->assertSame('0.000000', $rule('85044000', 'customs_duty')->rate, 'chargers are free');

        // Footnote rates: 25% or K0.65 per litre / K4.00 per kg, whichever is greater.
        $drink = $rule('22021020', 'customs_duty');
        $this->assertSame([RuleMethod::Compound, '0.250000', '0.6500', 'max', 90],
            [$drink->method, $drink->rate, $drink->specific_amount, $drink->combine->value, $drink->source_page]);
        $this->assertSame(['4.0000', 88], [$rule('15079000', 'customs_duty')->specific_amount, $rule('15079000', 'customs_duty')->source_page]);
        $this->assertSame([RuleMethod::Specific, '2.0000'], [$rule('22021020', 'excise')->method, $rule('22021020', 'excise')->specific_amount]);
        $this->assertSame(['customs_value', 'customs_duty', 'excise'], $rule('22021020', 'vat')->base_components);

        $this->assertEqualsCanonicalizing(['CD-ZM Kasumbalesa', 'TZ-ZM Nakonde', 'ZM-CD Kasumbalesa'],
            TradeRoute::supported()->get()->map(fn ($r) => "{$r->origin_iso2}-{$r->destination_iso2} {$r->border_post}")->all());

        // Two catalogue items share the T-shirt line.
        $this->assertSame(
            CatalogueItem::find('CAT-0001')->tariff_line_id,
            CatalogueItem::find('CAT-0002')->tariff_line_id
        );
    }

    public function test_a_full_seed_loads_the_starter_products_and_the_tariff_book_data(): void
    {
        $this->seed([SampleTariffSeeder::class, VerifiedTariffSeeder::class]);

        $this->assertSame(2, TariffSource::count());          // shared by all three folders
        $this->assertSame(7 + 229 + 31, TariffLine::count());              // starter, Ninth Schedule, common goods
        $this->assertSame(8 + 229 + 31, CatalogueItem::count());
        $this->assertSame(22 + 229 + 452 + 95, TariffRule::count());
        $this->assertSame(0, TariffSource::where('name', 'like', 'SAMPLE%')->count(), 'no made-up tariff source is left');
    }

    public function test_one_bad_row_in_the_last_file_rejects_the_whole_import(): void
    {
        $this->appendRow('exchange_rates.csv', 'ZMW,1,2026-11-16,,typo');

        try {
            $this->importer()->importDirectory($this->dir);
            $this->fail('Import should have been rejected');
        } catch (TariffImportException $e) {
            $this->assertSame('exchange_rates.csv', $e->errors[0]->file);
            $this->assertSame(3, $e->errors[0]->row);
        }

        $this->assertNothingSaved();
    }

    public function test_a_rule_row_without_a_page_number_rejects_the_import(): void
    {
        $this->appendRow('tariff_rules.csv', '61091000,excise,2,ad_valorem,0.05,,,,customs_value,,2026-01-01,,"'.self::BOOK.'",');

        $this->expectException(TariffImportException::class);
        $this->expectExceptionMessage('tariff_rules.csv row 24');
        try {
            $this->importer()->importDirectory($this->dir);
        } finally {
            $this->assertNothingSaved();
        }
    }

    public function test_a_dry_run_reports_counts_and_saves_nothing(): void
    {
        $counts = $this->importer()->importDirectory($this->dir, dryRun: true);

        $this->assertSame(22, $counts['tariff_rules.csv']);
        $this->assertNothingSaved();
    }

    public function test_importing_the_same_rows_twice_is_rejected_rather_than_edited(): void
    {
        $this->importer()->importDirectory($this->dir);
        $rate = TariffRule::first()->only(['id', 'rate', 'updated_at']);

        try {
            $this->importer()->importDirectory($this->dir);
            $this->fail('Second import should have been rejected');
        } catch (TariffImportException $e) {
            $this->assertStringContainsString('already exists', $e->getMessage());
        }

        $this->assertEquals($rate, TariffRule::find($rate['id'])->only(['id', 'rate', 'updated_at']));
        $this->assertSame(22, TariffRule::count());
    }

    public function test_a_misspelt_column_header_is_rejected(): void
    {
        $path = "{$this->dir}/tariff_lines.csv";
        File::put($path, str_replace('source_page', 'source_pg', File::get($path)));

        $this->expectException(TariffImportException::class);
        $this->expectExceptionMessage('missing columns: source_page; unknown columns: source_pg');
        $this->importer()->importDirectory($this->dir);
    }

    public function test_a_row_with_the_wrong_number_of_cells_is_rejected(): void
    {
        $this->appendRow('countries.csv', 'KE,Kenya,1');

        $this->expectException(TariffImportException::class);
        $this->expectExceptionMessage('countries.csv row 5: expected 4 columns, found 3');
        $this->importer()->importDirectory($this->dir);
    }

    public function test_a_spreadsheet_byte_order_mark_is_ignored(): void
    {
        $path = "{$this->dir}/countries.csv";
        File::put($path, "\xEF\xBB\xBF".File::get($path));

        $counts = $this->importer()->importDirectory($this->dir, dryRun: true);

        $this->assertSame(3, $counts['countries.csv']);
    }
}
