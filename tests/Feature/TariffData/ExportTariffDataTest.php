<?php

namespace Tests\Feature\TariffData;

use App\Enums\EstimateStatus;
use App\Enums\TradeDirection;
use App\Models\CatalogueItem;
use App\Models\TariffLine;
use App\Services\Estimate\EstimateRequest;
use App\Services\Estimate\EstimateResult;
use App\Services\Estimate\EstimateService;
use App\Services\TariffData\TariffCsvImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/**
 * The export tariff CSVs taken from the ZRA tariff book (database/data/verified/export-tariff-2026-01)
 * load cleanly and give the duties printed in the Ninth Schedule. Amounts worked out by hand.
 */
class ExportTariffDataTest extends TestCase
{
    use RefreshDatabase;
    use TariffFixtures;

    private const DIR = 'data/verified/export-tariff-2026-01';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        $this->seedTariffFixtures();   // Kasumbalesa route and a USD rate of 26.50
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function import(): array
    {
        $importer = $this->app->make(TariffCsvImporter::class);
        // The sources these rows cite live with the base data.
        $importer->import(['tariff_sources.csv' => database_path('data/sample/tariff_sources.csv')]);

        return $importer->importDirectory(database_path(self::DIR));
    }

    private function itemFor(string $hsCode): CatalogueItem
    {
        return CatalogueItem::whereHas('tariffLine', fn ($q) => $q->where('hs_code', $hsCode))->firstOrFail();
    }

    private function estimate(string $hsCode, array $input): EstimateResult
    {
        return $this->app->make(EstimateService::class)->estimate(new EstimateRequest(...$input + [
            'catalogueItemId' => $this->itemFor($hsCode)->id,
            'tradeRouteId' => $this->kasumbalesa->id,
            'currency' => 'ZMW',
        ]));
    }

    public function test_every_file_loads(): void
    {
        $this->assertSame([
            'tariff_lines.csv' => 229,
            'catalogue_items.csv' => 229,
            'product_aliases.csv' => 33,
            'tariff_rules.csv' => 229,
        ], $this->import());
    }

    public static function duties(): array
    {
        return [
            // 44.02, 40% (page 546)
            'charcoal, 40%' => ['44029000', ['declaredValue' => '1234.56'], '493.82'],
            // 2608.00.21 "free" (page 544): a sourced 0% row
            'zinc concentrate, free' => ['26080021', ['declaredValue' => '50000'], '0.00'],
            // 7404.00.00 ** in tonnes: max(25% x 10,000 = 2,500; 1,000 x 2 = 2,000)
            'copper scrap, percentage side' => ['74040000', ['declaredValue' => '10000', 'quantity' => '2'], '2500.00'],
            // max(25% x 4,000 = 1,000; 1,000 x 2 = 2,000)
            'copper scrap, per-tonne side' => ['74040000', ['declaredValue' => '4000', 'quantity' => '2'], '2000.00'],
            // 7204.41.00 * in kg: K80/t = K0.08/kg; max(25% x 1,000 = 250; 0.08 x 5,000 = 400)
            'steel turnings, per-kg side' => ['72044100', ['declaredValue' => '1000', 'quantity' => '5000'], '400.00'],
            // 7204.21.00 ** in kg: K1,000/t = K1/kg; max(25% x 8,000 = 2,000; 1 x 1,500 = 1,500)
            'stainless scrap, percentage side' => ['72042100', ['declaredValue' => '8000', 'quantity' => '1500'], '2000.00'],
            // 71.08 expanded to 7108.12.00, 15% (page 547)
            'unwrought gold, 15%' => ['71081200', ['declaredValue' => '26500'], '3975.00'],
        ];
    }

    #[DataProvider('duties')]
    public function test_duty_matches_the_schedule(string $hsCode, array $input, string $duty): void
    {
        $this->import();

        $result = $this->estimate($hsCode, $input);

        $this->assertSame(EstimateStatus::Estimated, $result->status, json_encode($result->missing));
        $this->assertCount(1, $result->lineItems);
        $this->assertSame('export_duty', $result->lineItems[0]->taxType->value);
        $this->assertSame($duty, $result->total);
    }

    public function test_copper_scrap_is_shown_in_usd_and_asks_for_tonnes(): void
    {
        $this->import();

        $result = $this->estimate('74040000', ['declaredValue' => '10000', 'quantity' => '2']);
        $this->assertSame('94.34', $result->display['total']);   // 2,500 / 26.50

        $service = $this->app->make(EstimateService::class);
        $this->assertSame(['quantity' => 't'], $service->requiredInputs($this->itemFor('74040000'), TradeDirection::Export));
        $this->assertSame([], $service->requiredInputs($this->itemFor('44072900'), TradeDirection::Export), 'a percentage rate needs no quantity');
        $this->assertSame('m3', $this->itemFor('44072900')->tariffLine->stat_unit->value);
    }

    public function test_every_line_and_rule_cites_the_tariff_book_with_a_page(): void
    {
        $this->import();

        $lines = TariffLine::with('source', 'rules.source')->get()
            ->filter(fn ($l) => $l->source->name === 'ZRA Customs and Excise Tariff, January 2026');

        $this->assertCount(229, $lines);
        foreach ($lines as $line) {
            $this->assertGreaterThan(0, $line->source_page);
            $this->assertCount(1, $line->rules);
            $this->assertSame('ZRA Customs and Excise Tariff, January 2026', $line->rules[0]->source->name);
            $this->assertContains($line->rules[0]->source_page, range(543, 550), $line->hs_code);
        }
    }
}
