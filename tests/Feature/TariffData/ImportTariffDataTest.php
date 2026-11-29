<?php

namespace Tests\Feature\TariffData;

use App\Enums\EstimateStatus;
use App\Models\CatalogueItem;
use App\Models\TariffRule;
use App\Models\TradeRoute;
use App\Services\Estimate\EstimateRequest;
use App\Services\Estimate\EstimateService;
use App\Services\TariffData\TariffCsvImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/**
 * The import rates taken from the ZRA tariff book (database/data/verified/import-tariff-2026-01) load on
 * top of the export tariff lines and give customs duty + 16% VAT on CIF. Amounts worked out by hand.
 */
class ImportTariffDataTest extends TestCase
{
    use RefreshDatabase;
    use TariffFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        config(['dutycalc.missing_freight_insurance' => 'zero']);
        $this->seedTariffFixtures();   // Nakonde import route, USD 26.50
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function import(): array
    {
        $importer = $this->app->make(TariffCsvImporter::class);
        $importer->import(['tariff_sources.csv' => database_path('data/sample/tariff_sources.csv')]);
        $importer->importDirectory(database_path('data/verified/export-tariff-2026-01'));

        return $importer->importDirectory(database_path('data/verified/import-tariff-2026-01'));
    }

    private function itemFor(string $hs): CatalogueItem
    {
        return CatalogueItem::whereHas('tariffLine', fn ($q) => $q->where('hs_code', $hs))->firstOrFail();
    }

    public function test_the_files_load_after_the_export_tariff(): void
    {
        $this->assertSame(['tariff_rules.csv' => 452], $this->import());
    }

    public static function imports(): array
    {
        return [
            // 44.02 charcoal: 40% duty (page 244). Duty 400; VAT 16% x (1,000 + 400) = 224.
            'charcoal, 40%' => ['44029000', ['declaredValue' => '1000'], '400.00', '224.00', '624.00'],
            // 7404.00.00 copper scrap: 15% (page 390). CIF 10,000 + 500 + 100 = 10,600; duty 1,590; VAT 16% x 12,190 = 1,950.40.
            'copper scrap, CIF' => ['74040000', ['declaredValue' => '10000', 'freight' => '500', 'insurance' => '100'],
                '1590.00', '1950.40', '3540.40'],
            // 2603.00.11 copper ore: free (page 103). Duty 0; VAT 16% x 5,000 = 800.
            'copper ore, free' => ['26030011', ['declaredValue' => '5000'], '0.00', '800.00', '800.00'],
        ];
    }

    #[DataProvider('imports')]
    public function test_import_charges_match_the_book(string $hs, array $input, string $duty, string $vat, string $total): void
    {
        $this->import();

        $result = $this->app->make(EstimateService::class)->estimate(new EstimateRequest(...$input + [
            'catalogueItemId' => $this->itemFor($hs)->id,
            'tradeRouteId' => $this->nakonde->id,
            'currency' => 'ZMW',
        ]));

        $this->assertSame(EstimateStatus::Estimated, $result->status, json_encode($result->missing));
        $this->assertSame(['customs_duty', 'vat'], array_map(fn ($l) => $l->taxType->value, $result->lineItems));
        $this->assertSame($duty, $result->lineItems[0]->amount);
        $this->assertSame($vat, $result->lineItems[1]->amount);
        $this->assertSame($total, $result->total);
        $this->assertSame('ZRA website: Tax Information, Value Added Tax', $result->lineItems[1]->sourceName);
    }

    public function test_lines_missing_from_the_main_tariff_are_unsupported_for_imports_only(): void
    {
        $this->import();
        $bismuth = $this->itemFor('81061000');

        $estimate = fn (TradeRoute $route) => $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: $bismuth->id, tradeRouteId: $route->id, currency: 'ZMW', declaredValue: '1000', quantity: '1'));

        $this->assertSame(EstimateStatus::Unsupported, $estimate($this->nakonde)->status);
        $this->assertSame(EstimateStatus::Estimated, $estimate($this->kasumbalesa)->status);
    }

    public function test_every_customs_duty_rule_cites_a_main_tariff_page(): void
    {
        $this->import();

        $duty = TariffRule::with('source')->where('tax_type', 'customs_duty')
            ->whereHas('source', fn ($q) => $q->where('name', 'ZRA Customs and Excise Tariff, January 2026'))->get();

        $this->assertCount(226, $duty);
        $this->assertTrue($duty->every(fn ($r) => $r->source_page >= 100 && $r->source_page <= 420));
    }
}
