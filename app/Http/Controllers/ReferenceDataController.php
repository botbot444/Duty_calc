<?php

namespace App\Http\Controllers;

use App\Enums\TradeDirection;
use App\Models\TradeRoute;
use App\Services\Estimate\SupportedCurrencies;
use Illuminate\Http\JsonResponse;

class ReferenceDataController extends Controller
{
    /** GET /api/routes – supported origins, destination and border posts. */
    public function routes(): JsonResponse
    {
        $routes = TradeRoute::supported()
            ->with('origin', 'destination')
            ->orderBy('origin_iso2')
            ->orderBy('border_post')
            ->get()
            ->filter(fn (TradeRoute $r) => $r->direction() !== null)   // only routes into or out of Zambia
            ->map(fn (TradeRoute $r) => $r->toPublicArray())           // includes the route's direction
            ->values();

        return response()->json(['routes' => $routes, 'default_direction' => TradeDirection::default()->value]);
    }

    /** GET /api/currencies – ZMW plus currencies with a rate in force today. */
    public function currencies(SupportedCurrencies $currencies): JsonResponse
    {
        return response()->json(['currencies' => $currencies->all()]);
    }
}
