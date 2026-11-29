<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class TestExchangeApis extends Command
{
    protected $signature = 'dutycalc:test-apis {currency=ZAR}';
    protected $description = 'Test each exchange rate API individually';

    public function handle(): int
    {
        $currency = strtoupper($this->argument('currency'));
        $key = config('services.exchangerate.key');

        $this->info("Testing for: {$currency} → ZMW");
        $this->newLine();

        // --- Test 1: ExchangeRate-API ---
        $this->comment('1. ExchangeRate-API');
        if (empty($key)) {
            $this->error('   ✗ API key is missing (EXCHANGERATE_API_KEY not set in .env)');
        } else {
            try {
                $url = "https://v6.exchangerate-api.com/v6/{$key}/latest/{$currency}";
                $response = Http::timeout(10)->get($url);
                $this->line('   URL: '.str_replace($key, '***', $url));   // never print the API key
                $this->line("   Status: {$response->status()}");

                if ($response->failed()) {
                    $this->error("   ✗ Request failed");
                    $this->line("   Body: " . $response->body());
                } else {
                    $data = $response->json();
                    $this->line("   Result: " . ($data['result'] ?? 'unknown'));

                    if (($data['result'] ?? '') === 'success') {
                        $rate = $data['conversion_rates']['ZMW'] ?? null;
                        if ($rate !== null) {
                            $this->info("   ✓ Rate: {$rate}");
                        } else {
                            $this->error("   ✗ ZMW not in conversion_rates");
                        }
                    } else {
                        $this->error("   ✗ Error type: " . ($data['error-type'] ?? 'unknown'));
                    }
                }
            } catch (\Throwable $e) {
                $this->error("   ✗ Exception: " . $e->getMessage());
            }
        }

        $this->newLine();

        // --- Test 2: Frankfurter ---
        $this->comment('2. Frankfurter');
        try {
            $url = "https://api.frankfurter.dev/v2/rate/{$currency}/ZMW";
            $response = Http::timeout(10)->get($url);
            $this->line("   URL: {$url}");
            $this->line("   Status: {$response->status()}");

            if ($response->failed()) {
                $this->error("   ✗ Request failed");
                $this->line("   Body: " . $response->body());
            } else {
                $data = $response->json();
                $rate = $data['rate'] ?? null;
                if ($rate !== null) {
                    $this->info("   ✓ Rate: {$rate}");
                } else {
                    $this->error("   ✗ No 'rate' in response");
                    $this->line("   Response: " . json_encode($data));
                }
            }
        } catch (\Throwable $e) {
            $this->error("   ✗ Exception: " . $e->getMessage());
        }

        $this->newLine();

        // --- Test 3: Frankfurter currencies list ---
        $this->comment('3. Does Frankfurter list ZMW?');
        try {
            $response = Http::timeout(10)->get('https://api.frankfurter.dev/v2/currencies');
            if ($response->successful()) {
                $currencies = $response->json();
                $codes = array_column($currencies, 'iso_code');
                $this->line("   ZMW supported: " . (in_array('ZMW', $codes) ? 'YES' : 'NO'));
                $this->line("   ZAR supported: " . (in_array('ZAR', $codes) ? 'YES' : 'NO'));
                $this->line("   Total currencies: " . count($codes));
            } else {
                $this->error("   ✗ Could not fetch currency list");
            }
        } catch (\Throwable $e) {
            $this->error("   ✗ Exception: " . $e->getMessage());
        }

        return self::SUCCESS;
    }
}