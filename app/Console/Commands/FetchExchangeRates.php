<?php

namespace App\Console\Commands;

use App\Services\Estimate\ExchangeRateProvider;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class FetchExchangeRates extends Command
{
    protected $signature = 'dutycalc:fetch-rates';
    protected $description = 'Fetch and store today\'s exchange rates for all supported currencies';

    public function handle(ExchangeRateProvider $provider): int
    {
        $currencies = config('dutycalc.supported_currencies', ['USD', 'ZAR', 'GBP', 'EUR']);
        $now = CarbonImmutable::now(config('app.timezone'));

        foreach ($currencies as $currency) {
            $fx = $provider->rateFor($currency, $now);
            $this->line($fx === null
                ? "{$currency}: no rate (live sources failed and none is in force)"
                : "{$currency}: {$fx->rate_to_zmw} ({$fx->source}, from {$fx->effective_from->toDateString()})");
        }

        return self::SUCCESS;
    }
}