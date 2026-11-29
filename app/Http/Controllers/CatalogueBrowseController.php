<?php

namespace App\Http\Controllers;

use App\Services\Catalogue\CatalogueCategories;
use Illuminate\Http\JsonResponse;

class CatalogueBrowseController extends Controller
{
    /**
     * GET /api/catalogue/browse – every usable product with its category, and the categories with
     * their counts, for the "Browse products" screen. Loaded once when the trader opens it.
     */
    public function __invoke(CatalogueCategories $categories): JsonResponse
    {
        $browse = $categories->browse();

        // Category labels in the trader's language (English until the translations arrive).
        $browse['categories'] = array_map(fn (array $c) => ['label' => __($c['label'])] + $c, $browse['categories']);

        return response()->json($browse);
    }
}
