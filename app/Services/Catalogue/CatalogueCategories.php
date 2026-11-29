<?php

namespace App\Services\Catalogue;

use App\Models\CatalogueItem;
use Illuminate\Support\Collection;

/**
 * Groups the catalogue for "Browse products" (config/catalogue.php). A product's category is
 * found from its HS code by the longest matching prefix, so it needs no column of its own and a
 * newly imported product lands in a category straight away.
 */
class CatalogueCategories
{
    public const OTHER = 'other';

    /** @var array<string, string> HS prefix => category key */
    private array $byPrefix = [];

    public function __construct()
    {
        foreach ($this->definitions() as $key => $category) {
            foreach ($category['prefixes'] as $prefix) {
                $this->byPrefix[$prefix] = $key;
            }
        }
    }

    public function categoryFor(string $hsCode): string
    {
        for ($length = min(8, strlen($hsCode)); $length >= 2; $length--) {
            $key = $this->byPrefix[substr($hsCode, 0, $length)] ?? null;
            if ($key !== null) {
                return $key;
            }
        }

        return self::OTHER;
    }

    /**
     * Every usable product (active, on a tariff line in force today), A–Z, with its category,
     * and the categories that have products, in the configured order with their counts.
     *
     * @return array{categories: list<array{key: string, label: string, count: int}>, items: list<array<string, string>>}
     */
    public function browse(): array
    {
        /** @var Collection<int, CatalogueItem> $products */
        $products = CatalogueItem::active()
            ->whereHas('tariffLine', fn ($q) => $q->inForce())
            ->with('tariffLine')
            ->orderBy('display_name')
            ->get();

        $items = $products->map(fn (CatalogueItem $item) => [
            'id' => $item->id,
            'name' => $item->display_name,
            'hs_code' => $item->tariffLine->hs_code,
            'official_description' => $item->tariffLine->official_description,
            'stat_unit' => $item->tariffLine->stat_unit->value,
            'category' => $this->categoryFor($item->tariffLine->hs_code),
        ])->values();

        $counts = $items->countBy('category');
        $categories = [];
        foreach ($this->definitions() as $key => $category) {
            if ($counts->has($key)) {
                $categories[] = ['key' => $key, 'label' => $category['label'], 'count' => $counts[$key]];
            }
        }

        return ['categories' => $categories, 'items' => $items->all()];
    }

    /** @return array<string, array{label: string, prefixes: list<string>}> */
    private function definitions(): array
    {
        return config('catalogue.categories', []);
    }
}
