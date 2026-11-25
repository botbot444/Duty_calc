<?php

namespace App\Services\Estimate;

use App\Models\ExchangeRate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Carbon\CarbonImmutable;

class ExchangeRateProvider
{
    public function getRateToZmw(string $currency, CarbonImmutable $now): ?string
    {
        if (strtoupper($currency) === ExchangeRate::BASE_CURRENCY) {
            return '1';
        }

        $cacheKey = "exchange_rate_{$currency}_ZMW";

        // Tier 1: Cache (fast path, 1 hour)
        $cached = Cache::get($cacheKey);
        if ($cached !== null) {
            return $cached;
        }

        // Tier 2: Live API
        $rate = $this->fetchFromExchangeRateApi($currency)
            ?? $this->fetchFromFrankfurter($currency);

        if ($rate !== null) {
            // Save to DB for audit & offline fallback
            $this->storeRate($currency, $rate, $now);

            // Cache for 1 hour to avoid hammering the API
            Cache::put($cacheKey, $rate, now()->addHour());

            return $rate;
        }

        // Tier 3: Fallback to the latest rate stored in the DB
        $fallback = $this->getLatestStoredRate($currency);

        if ($fallback !== null) {
            // Optionally cache the fallback too, but with a shorter TTL
            Cache::put($cacheKey, $fallback, now()->addMinutes(15));

            return $fallback;
        }

        // Tier 4: Nothing at all
        return null;
    }

    private function fetchFromExchangeRateApi(string $currency): ?string
    {
        $apiKey = config('services.exchangerate.key');
        if (!$apiKey) return null;

        try {
            $response = Http::timeout(5)->get("https://v6.exchangerate-api.com/v6/{$apiKey}/latest/{$currency}");
             if ($response->failed()) {
            \Log::warning("ExchangeRate-API failed for {$currency}", [
                'status' => $response->status(),
                'body' => substr($response->body(), 0, 200),
            ]);
            return null;
        }

            $data = $response->json();
            if (($data['result'] ?? '') !== 'success') return null;

            $rate = $data['conversion_rates']['ZMW'] ?? null;
            return $rate !== null ? (string) $rate : null;
        } catch (\Throwable $e) {
            \Log::warning("ExchangeRate-API exception for {$currency}: {$e->getMessage()}");
            
            return null; // Network error → try next tier
        }
    }

    private function fetchFromFrankfurter(string $currency): ?string
    {
        try {
            $response = Http::timeout(5)->get("https://api.frankfurter.dev/v2/rate/{$currency}/ZMW");
            if ($response->failed()) return null;

            $data = $response->json();
            $rate = $data['rate'] ?? null;
            return $rate !== null ? (string) $rate : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Save the rate to the database so we have an audit trail and an offline fallback.
     */
    private function storeRate(string $currency, string $rate, CarbonImmutable $now): void
    {
        // Avoid creating duplicate rows if we already have a rate for today
        $existing = ExchangeRate::where('currency', $currency)
            ->whereDate('effective_from', $now->toDateString())
            ->first();

        if ($existing) {
            return;
        }

        ExchangeRate::create([
            'currency' => $currency,
            'rate_to_zmw' => $rate,
            'effective_from' => $now->toDateString(),
            'source' => 'API (ExchangeRate-API / Frankfurter)',
        ]);
    }

    /**
     * Tier 3: the most recent rate we have stored, regardless of age.
     */
    private function getLatestStoredRate(string $currency): ?string
    {
        $fx = ExchangeRate::where('currency', $currency)
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();

        return $fx?->rate_to_zmw;
    }
}