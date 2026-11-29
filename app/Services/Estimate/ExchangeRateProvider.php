<?php

namespace App\Services\Estimate;

use App\Models\ExchangeRate;
use App\Services\TariffData\TariffDataValidator;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * The exchange rate an estimate uses, kept up to date from a live source.
 *
 * Live rates go into the same rate history as rates entered by hand: once a day a fetched
 * rate becomes a new exchange_rates row starting today, and the currency's open rate is
 * ended the day before (rates are never edited in place). So every estimate still points at
 * one stored row with a source and a date.
 *
 * 1. A rate already starting today (fetched earlier today, or entered by an admin) is used as is.
 * 2. Otherwise ask ExchangeRate-API (needs EXCHANGERATE_API_KEY), then Frankfurter.
 * 3. If both fail, use the rate in force today. An ended or future rate is never used.
 *
 * Rates are read from the response text as decimal strings, never through a float.
 */
class ExchangeRateProvider
{
    public const SOURCE = 'Live rate (ExchangeRate-API / Frankfurter)';

    /** After a failed fetch, don't try again for this long (traders would wait for each timeout). */
    private const RETRY_AFTER_MINUTES = 15;

    public function __construct(private readonly TariffDataValidator $validator) {}

    public function rateFor(string $currency, CarbonImmutable $now): ?ExchangeRate
    {
        $currency = strtoupper($currency);
        $today = $now->setTimezone(config('app.timezone'))->toDateString();

        $inForce = $this->inForce($currency, $now);
        if ($inForce !== null && $inForce->effective_from->toDateString() === $today) {
            return $inForce;
        }

        $retryKey = "exchange_rate_fetch_failed_{$currency}";
        if (! Cache::has($retryKey)) {
            $rate = $this->fetchFromExchangeRateApi($currency) ?? $this->fetchFromFrankfurter($currency);

            if ($rate !== null && ($stored = $this->store($currency, $rate, $today)) !== null) {
                return $stored;
            }

            Cache::put($retryKey, true, now()->addMinutes(self::RETRY_AFTER_MINUTES));
        }

        return $inForce;
    }

    private function inForce(string $currency, CarbonImmutable $now): ?ExchangeRate
    {
        return ExchangeRate::where('currency', $currency)->inForce($now)->orderByDesc('effective_from')->first();
    }

    private function fetchFromExchangeRateApi(string $currency): ?string
    {
        $key = config('services.exchangerate.key');
        if (! $key) {
            return null;
        }

        try {
            $response = Http::timeout(5)->get("https://v6.exchangerate-api.com/v6/{$key}/latest/{$currency}");
            if ($response->failed() || ($response->json('result') ?? '') !== 'success') {
                Log::warning("ExchangeRate-API gave no rate for {$currency}", ['status' => $response->status()]);

                return null;
            }

            return $this->decimal($response->body(), '"ZMW"');
        } catch (\Throwable $e) {
            Log::warning("ExchangeRate-API failed for {$currency}: {$e->getMessage()}");

            return null;
        }
    }

    private function fetchFromFrankfurter(string $currency): ?string
    {
        try {
            $response = Http::timeout(5)->get("https://api.frankfurter.dev/v2/rate/{$currency}/ZMW");

            return $response->failed() ? null : $this->decimal($response->body(), '"rate"');
        } catch (\Throwable $e) {
            Log::warning("Frankfurter failed for {$currency}: {$e->getMessage()}");

            return null;
        }
    }

    /**
     * The number after a JSON key, taken from the raw text so it never passes through a float.
     * Rounded half up to the column's 8 decimals; zero, negative or garbled values give null.
     */
    private function decimal(string $body, string $jsonKey): ?string
    {
        if (! preg_match('/'.preg_quote($jsonKey, '/').'\s*:\s*(-?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?)/', $body, $m)) {
            return null;
        }

        $rate = BigDecimal::of($m[1])->toScale(8, RoundingMode::HALF_UP);

        return $rate->isPositive() ? (string) $rate : null;
    }

    /** Add today's rate and end the open one the day before. Null if a rate already starts today or the row is refused. */
    private function store(string $currency, string $rate, string $today): ?ExchangeRate
    {
        try {
            return $this->storeOrThrow($currency, $rate, $today);
        } catch (\RuntimeException $e) {
            Log::warning("Live {$currency} rate {$rate} was refused: {$e->getMessage()}");

            return null;
        }
    }

    private function storeOrThrow(string $currency, string $rate, string $today): ?ExchangeRate
    {
        return DB::transaction(function () use ($currency, $rate, $today) {
            $open = ExchangeRate::where('currency', $currency)->whereNull('effective_to')->lockForUpdate()->first();
            if ($open !== null) {
                if ($open->effective_from->toDateString() >= $today) {
                    return null;
                }
                $open->update(['effective_to' => CarbonImmutable::parse($today)->subDay()->toDateString()]);
            }

            $result = $this->validator->exchangeRates([['row' => 1, 'data' => [
                'currency' => $currency,
                'rate_to_zmw' => $rate,
                'effective_from' => $today,
                'effective_to' => null,
                'source' => self::SOURCE,
            ]]], 'live rate');

            if (! $result->passes()) {
                // Rolls the transaction back, so the open rate is not left ended.
                throw new \RuntimeException(implode('; ', array_map(fn ($e) => $e->message, $result->errors)));
            }

            return ExchangeRate::create($result->records[0]);
        });
    }
}
