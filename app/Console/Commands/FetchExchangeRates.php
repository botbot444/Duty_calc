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
            $rate = $provider->getRateToZmw($currency, $now);
            $this->line("{$currency}: " . ($rate ?? 'FAILED'));
        }

        return self::SUCCESS;
    }
}