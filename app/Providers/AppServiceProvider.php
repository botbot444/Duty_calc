<?php

namespace App\Providers;

use App\Services\Identification\ClaudeIdentificationClient;
use App\Services\Identification\FakeHsClassifier;
use App\Services\Identification\FakeIdentificationClient;
use App\Services\Identification\GeminiIdentificationClient;
use App\Services\Identification\HsClassifier;
use App\Services\Identification\HttpIdentificationClient;
use App\Services\Identification\IdentificationClient;
use App\Services\Identification\NoHsClassifier;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // IDENTIFICATION_DRIVER=fake (default, no network), http (the AI engineer's service)
        // claude (Claude vision, key in ANTHROPIC_API_KEY) or gemini (Google Gemini, key in GEMINI_API_KEY).
        $this->app->singleton(IdentificationClient::class, function () {
            $config = config('services.identification');

            return match ($config['driver']) {
                'http' => new HttpIdentificationClient($config),
                'claude' => new ClaudeIdentificationClient(config('services.anthropic') + ['retries' => $config['retries']]),
                'gemini' => new GeminiIdentificationClient(config('services.gemini') + ['retries' => $config['retries']]),
                'fake' => new FakeIdentificationClient,
                default => throw new \InvalidArgumentException("Unknown IDENTIFICATION_DRIVER \"{$config['driver']}\""),
            };
        });

        // The photo's HS heading step. Claude and Gemini have one; the http service ranks catalogue IDs only.
        $this->app->singleton(HsClassifier::class, fn ($app) => match (config('services.identification.driver')) {
            'claude', 'gemini' => $app->make(IdentificationClient::class),
            'fake' => new FakeHsClassifier,
            default => new NoHsClassifier,
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
