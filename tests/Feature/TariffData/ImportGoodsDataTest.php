<?php

namespace Tests\Feature\TariffData;

use App\Enums\EstimateStatus;
use App\Models\CatalogueItem;
use App\Services\Estimate\EstimateRequest;
use App\Services\Estimate\EstimateService;
use App\Services\TariffData\TariffCsvImporter;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/**
 * Common import goods (database/data/verified/import-goods-2026-01), rates from the ZRA tariff book.
 * Imports on the Nakonde route; amounts in ZMW worked out by hand.
 */
class ImportGoodsDataTest extends TestCase
{
    use RefreshDatabase;
    use TariffFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        config(['dutycalc.missing_freight_insurance' => 'zero']);
        $this->seedTariffFixtures();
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

        return $importer->importDirectory(database_path('data/verified/import-goods-2026-01'));
    }

    public function test_the_files_load(): void
    {
        $this->assertSame([
            'tariff_lines.csv' => 31,
            'catalogue_items.csv' => 31,
            'product_aliases.csv' => 88,
            'tariff_rules.csv' => 95,
        ], $this->import());
    }

    public static function goods(): array
    {
        return [
            // 25% or K1/kg, greater: max(125, 100) = 125; maize flour is VAT exempt.
            'mealie meal, K500 for 100 kg' => ['CAT-2001', '500', '100', ['customs_duty' => '125.00', 'vat' => '0.00'], '125.00'],
            // 25% or K1/kg: max(250, 400) = 400 (per-kg side); VAT 16% x 1,400 = 224.
            'wheat flour, K1,000 for 400 kg' => ['CAT-2002', '1000', '400', ['customs_duty' => '400.00', 'vat' => '224.00'], '624.00'],
            // 25% or K2.50/kg: max(500, 250) = 500; VAT 16% x 2,500 = 400.
            'salaula, K2,000 for 100 kg' => ['CAT-2022', '2000', '100', ['customs_duty' => '500.00', 'vat' => '400.00'], '900.00'],
            // Free; VAT 16% x 3,000 = 480.
            'smartphone, K3,000' => ['CAT-2025', '3000', null, ['customs_duty' => '0.00', 'vat' => '480.00'], '480.00'],
            // 25% = 250; excise 20% x 1,250 = 250; VAT 16% x 1,500 = 240.
            'shampoo, K1,000' => ['CAT-2015', '1000', null, ['customs_duty' => '250.00', 'excise' => '250.00', 'vat' => '240.00'], '740.00'],
            // 5% = 500; excise K40 x 5 t = 200; VAT 16% x 10,700 = 1,712.
            'cement, K10,000 for 5 t' => ['CAT-2030', '10000', '5', ['customs_duty' => '500.00', 'excise' => '200.00', 'vat' => '1712.00'], '2412.00'],
        ];
    }

    #[DataProvider('goods')]
    public function test_import_charges(string $item, string $value, ?string $quantity, array $lines, string $total): void
    {
        $this->import();

        $result = $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: $item, tradeRouteId: $this->nakonde->id, currency: 'ZMW', declaredValue: $value, quantity: $quantity));

        $this->assertSame(EstimateStatus::Estimated, $result->status, json_encode($result->missing));
        $this->assertSame($lines, collect($result->lineItems)->mapWithKeys(fn ($l) => [$l->taxType->value => $l->amount])->all());
        $this->assertSame($total, $result->total);
    }

    public function test_exports_of_these_goods_carry_a_sourced_zero_export_duty(): void
    {
        $this->import();

        $result = $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: 'CAT-2003', tradeRouteId: $this->kasumbalesa->id, currency: 'ZMW', declaredValue: '5000'));

        $this->assertSame(EstimateStatus::Estimated, $result->status);
        $this->assertSame('0.00', $result->total);
        $this->assertSame(543, $result->lineItems[0]->sourcePage);
    }

    public function test_the_traders_words_find_the_goods(): void
    {
        $this->import();

        $this->getJson('/api/catalogue/search?q=mealie%20meal&lang=en')->assertOk()->assertJsonPath('results.0.id', 'CAT-2001');
        $this->assertSame('Second-hand clothes (salaula)', CatalogueItem::find('CAT-2022')->display_name);
    }
}
