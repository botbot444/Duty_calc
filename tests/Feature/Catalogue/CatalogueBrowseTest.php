<?php

namespace Tests\Feature\Catalogue;

use App\Services\Catalogue\CatalogueCategories;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/** "Browse products": categories from HS codes (config/catalogue.php) and GET /api/catalogue/browse. */
class CatalogueBrowseTest extends TestCase
{
    use RefreshDatabase;
    use TariffFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        $this->seedTariffFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public static function codes(): array
    {
        return [
            'rice (chapter 10)' => ['10063000', 'food'],
            'salt (2501, before ores at 25)' => ['25010090', 'food'],
            'cement (2523)' => ['25232900', 'building'],
            'copper ore (26)' => ['26030011', 'ores'],
            'shampoo (33)' => ['33051000', 'household'],
            'blankets (6301, before clothing at 63)' => ['63014000', 'household'],
            'salaula (63)' => ['63090000', 'clothing'],
            'roofing sheets (7210, before metals at 72)' => ['72104100', 'building'],
            'pots (7323)' => ['73239300', 'household'],
            'copper scrap (74)' => ['74040000', 'metals'],
            'smartphone (85)' => ['85171300', 'electrical'],
            'bicycle (87)' => ['87120000', 'transport'],
            'charcoal (44)' => ['44029000', 'timber'],
            'gold (71)' => ['71081200', 'precious'],
            'unlisted chapter (95, toys)' => ['95030000', 'other'],
        ];
    }

    #[DataProvider('codes')]
    public function test_the_longest_hs_prefix_picks_the_category(string $hs, string $category): void
    {
        $this->assertSame($category, $this->app->make(CatalogueCategories::class)->categoryFor($hs));
    }

    public function test_browse_lists_usable_products_with_their_category_and_counts(): void
    {
        $response = $this->getJson('/api/catalogue/browse')->assertOk();

        // 7 usable fixture products; the retired CAT-0099 is left out.
        $items = collect($response->json('items'));
        $this->assertCount(7, $items);
        $this->assertNotContains('CAT-0099', $items->pluck('id'));
        $this->assertSame(['id', 'name', 'hs_code', 'official_description', 'stat_unit', 'category'], array_keys($items->first()));
        $this->assertSame($items->pluck('name')->sort()->values()->all(), $items->pluck('name')->all(), 'A to Z');

        // Groups in the configured order, only those with products, with counts that add up.
        $this->assertSame([
            ['key' => 'food', 'label' => 'Food and drink', 'count' => 4],          // rice, sugar, soft drink, cooking oil
            ['key' => 'clothing', 'label' => 'Clothes, shoes and hair', 'count' => 2],
            ['key' => 'electrical', 'label' => 'Phones, electrical and solar', 'count' => 1],
        ], array_map(fn ($c) => ['key' => $c['key'], 'label' => $c['label'], 'count' => $c['count']], $response->json('categories')));
    }

    public function test_the_trader_page_offers_browsing_from_search_and_suggestions(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('Browse products by group')
            ->assertSee('Browse all products')
            ->assertSee('data-screen="browse"', false)
            ->assertSee('Filter by name or HS code');
    }
}
