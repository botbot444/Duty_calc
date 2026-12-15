<?php

namespace Tests\Feature\TariffData;

use App\Enums\EstimateStatus;
use App\Enums\TaxType;
use App\Models\CatalogueItem;
use App\Models\ProductAlias;
use App\Models\TariffLine;
use App\Models\TariffRule;
use App\Models\TariffSource;
use App\Models\TradeRoute;
use App\Services\Catalogue\CatalogueSearchService;
use App\Services\Estimate\EstimateRequest;
use App\Services\Estimate\EstimateService;
use Database\Seeders\CommonGoodsSurtaxSeeder;
use Database\Seeders\EverydayGoodsSeeder;
use Database\Seeders\ExtractedTariffSeeder;
use Database\Seeders\SampleTariffSeeder;
use Database\Seeders\SurtaxSeeder;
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

        $this->checkEverydayGoods();
    }

    /** Everyday goods load on top of the book, and each search word finds its product. */
    private function checkEverydayGoods(): void
    {
        $this->seed(EverydayGoodsSeeder::class);

        $goods = CatalogueItem::where('id', 'like', 'CAT-3___')->with('tariffLine.rules')->get();
        $this->assertGreaterThanOrEqual(100, $goods->count());

        $search = $this->app->make(CatalogueSearchService::class);
        foreach (ProductAlias::whereIn('catalogue_item_id', $goods->pluck('id'))->get() as $alias) {
            $this->assertContains($alias->catalogue_item_id, array_column($search->search($alias->alias), 'id'), "\"{$alias->alias}\"");
        }
        foreach (['toothpaste', 'tooth paste', 'Tooth Paste'] as $words) {
            $this->assertSame('Toothpaste', $search->search($words)[0]['name']);
        }

        // Rates the book does not state clearly are left out, not guessed.
        $this->assertEqualsCanonicalizing(
            ['Bath soap (bar)', 'Laundry soap (bar)', 'Candles', 'Chitenge (printed cotton cloth)', 'Ballpoint pens', 'Cooking oil (sunflower)'],
            $goods->filter(fn (CatalogueItem $i) => $i->tariffLine->rules->isEmpty())->pluck('display_name')->all(),
        );

        config(['dutycalc.missing_freight_insurance' => 'zero']);
        $route = TradeRoute::where('border_post', 'Nakonde')->firstOrFail();
        $estimate = fn (string $name, string $value, ?string $quantity = null) => $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: $goods->firstWhere('display_name', $name)->id, tradeRouteId: $route->id, currency: 'ZMW', declaredValue: $value, quantity: $quantity));

        // Before surtax is loaded. Toothpaste: duty free; VAT 16% x 1,000.
        $this->assertSame('160.00', $estimate('Toothpaste', '1000')->total);
        $usedVat = $goods->firstWhere('display_name', 'Toothpaste')->tariffLine->rules->firstWhere('tax_type', TaxType::Vat);

        $this->seed(SurtaxSeeder::class);

        // The VAT rule that estimate used is ended, not edited.
        $this->assertSame(['customs_value', 'customs_duty'], $usedVat->refresh()->base_components);
        $this->assertSame(now()->subDay()->toDateString(), $usedVat->effective_to->toDateString());

        // Toothpaste: surtax 10% = 100; VAT 16% x 1,100 = 176.
        $this->assertSame('276.00', $estimate('Toothpaste', '1000')->total);
        // Whole chicken, VAT exempt: 40% = 400; surtax 20% of the customs value = 200.
        $this->assertSame('600.00', $estimate('Whole chicken (frozen)', '1000')->total);
        // Toothbrushes have no surtax: 25% = 250; VAT 16% x 1,250 = 200.
        $this->assertSame('450.00', $estimate('Toothbrush', '1000')->total);
        // Bottled water, K500 for 100 l: max(125, 65) = 125; excise K1/l = 100; surtax 5% = 25; VAT 16% x 750 = 120.
        $this->assertSame('370.00', $estimate('Bottled water', '500', '100')->total);
        // Margarine, K1,000 for 100 kg: max(250, 400) = 400; surtax 10% = 100; VAT 16% x 1,500 = 240.
        $this->assertSame('740.00', $estimate('Margarine', '1000', '100')->total);
        $this->assertSame(EstimateStatus::Unsupported, $estimate('Bath soap (bar)', '1000')->status);

        // The starter products and common import goods.
        $this->seed(CommonGoodsSurtaxSeeder::class);
        $goods = CatalogueItem::whereIn('display_name', ['Rice (milled)', 'Shampoo', 'Spaghetti and macaroni', 'Soft drink (fizzy and sweetened)', 'Smartphone'])->get();
        $estimate = fn (string $name, string $value, ?string $quantity = null) => $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: $goods->firstWhere('display_name', $name)->id, tradeRouteId: $route->id, currency: 'ZMW', declaredValue: $value, quantity: $quantity));

        // Rice, zero-rated or exempt from VAT: 15% = 150; surtax 10% = 100.
        $this->assertSame('250.00', $estimate('Rice (milled)', '1000')->total);
        // Shampoo: 25% = 250; excise 20% x 1,250 = 250; surtax 5% = 50; VAT 16% x 1,550 = 248.
        $this->assertSame('798.00', $estimate('Shampoo', '1000')->total);
        // Pasta: 25% = 250; surtax 20% = 200; VAT 16% x 1,450 = 232.
        $this->assertSame('682.00', $estimate('Spaghetti and macaroni', '1000')->total);
        // Soft drinks, K500 for 100 l: max(125, 65) = 125; excise K2/l = 200; surtax 10% = 50; VAT 16% x 875 = 140.
        $this->assertSame('515.00', $estimate('Soft drink (fizzy and sweetened)', '500', '100')->total);
        // Smartphones have none.
        $this->assertNotContains('surtax', array_column($estimate('Smartphone', '1000')->toArray()['line_items'], 'tax_type'));

        // Every line with surtax counts it in the value VAT is charged on.
        $surtaxed = TariffRule::where('tax_type', 'surtax')->pluck('tariff_line_id');
        $this->assertCount(69 + 26, $surtaxed);
        $vat = TariffRule::whereIn('tariff_line_id', $surtaxed)->where('tax_type', 'vat')->whereNull('effective_to')->get();
        $this->assertCount(69 + 26, $vat);
        $this->assertTrue($vat->every(fn (TariffRule $r) => in_array('surtax', $r->base_components, true)));
    }
}
