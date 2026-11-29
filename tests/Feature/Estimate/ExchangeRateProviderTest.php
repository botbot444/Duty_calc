<?php

namespace Tests\Feature\Estimate;

use App\Enums\EstimateStatus;
use App\Models\ExchangeRate;
use App\Services\Estimate\EstimateRequest;
use App\Services\Estimate\EstimateResult;
use App\Services\Estimate\EstimateService;
use App\Services\Estimate\ExchangeRateProvider;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/**
 * Live exchange rates: fetched once a day into the rate history (old rate ended, new row with a
 * source), never read through a float, and the stored in-force rate when the sources fail.
 * The fixtures hold USD 1 = ZMW 26.50 from 2026-11-16, open-ended.
 */
class ExchangeRateProviderTest extends TestCase
{
    use RefreshDatabase;
    use TariffFixtures;

    private const FRANKFURTER = 'api.frankfurter.dev/*';

    private const EXCHANGERATE_API = 'v6.exchangerate-api.com/*';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        config(['services.exchangerate.key' => null]);
        $this->seedTariffFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function estimateInUsd(string $value = '100'): EstimateResult
    {
        return $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: 'CAT-0001',
            tradeRouteId: $this->kasumbalesa->id,
            currency: 'USD',
            declaredValue: $value,
        ));
    }

    private function usdRows(): array
    {
        return ExchangeRate::where('currency', 'USD')->orderBy('effective_from')->get()
            ->map(fn ($r) => [$r->rate_to_zmw, $r->effective_from->toDateString(), $r->effective_to?->toDateString(), $r->source])
            ->all();
    }

    public function test_a_live_rate_is_added_to_the_history_and_the_old_rate_is_ended(): void
    {
        Http::fake([self::FRANKFURTER => Http::response('{"base":"USD","quote":"ZMW","rate":20.845}')]);

        $result = $this->estimateInUsd('100');

        $this->assertSame(EstimateStatus::Estimated, $result->status);
        $this->assertSame('20.84500000', $result->valuation['exchange_rate']);
        $this->assertSame('2026-11-20', $result->valuation['exchange_rate_date']);
        $this->assertSame('2084.50', $result->valuation['value_for_duty_zmw']);   // 100 x 20.845
        $this->assertStringContainsString('USD 1 = ZMW 20.84500000 ('.ExchangeRateProvider::SOURCE.', from 2026-11-20)', implode("\n", $result->assumptions));

        $this->assertSame([
            ['26.50000000', '2026-11-16', '2026-11-19', 'Test rate'],
            ['20.84500000', '2026-11-20', null, ExchangeRateProvider::SOURCE],
        ], $this->usdRows());
    }

    public function test_exchangerate_api_is_tried_first_and_the_rate_is_rounded_half_up_without_a_float(): void
    {
        config(['services.exchangerate.key' => 'test-key']);
        Http::fake([
            self::EXCHANGERATE_API => Http::response('{"result":"success","conversion_rates":{"USD":1,"ZMW":26.123456785}}'),
            self::FRANKFURTER => Http::response('{"rate":99}'),
        ]);

        $this->assertSame('26.12345679', $this->estimateInUsd()->valuation['exchange_rate']);
        Http::assertSentCount(1);
    }

    public function test_the_rate_is_fetched_once_a_day(): void
    {
        Http::fake([self::FRANKFURTER => Http::sequence()->push('{"rate":20.845}')->push('{"rate":21.1}')]);

        $this->estimateInUsd();
        $this->estimateInUsd();
        Http::assertSentCount(1);

        Carbon::setTestNow(Carbon::parse('2026-11-21 08:00', 'Africa/Lusaka'));
        $this->assertSame('21.10000000', $this->estimateInUsd()->valuation['exchange_rate']);
        Http::assertSentCount(2);
        $this->assertSame('2026-11-20', ExchangeRate::where('rate_to_zmw', '20.845')->value('effective_to')->toDateString());
    }

    public function test_when_the_sources_fail_the_rate_in_force_is_used_and_not_retried_at_once(): void
    {
        Http::fake([self::FRANKFURTER => Http::response('down', 503)]);

        $this->assertSame('26.50000000', $this->estimateInUsd()->valuation['exchange_rate']);
        $this->assertSame('26.50000000', $this->estimateInUsd()->valuation['exchange_rate']);

        Http::assertSentCount(1);   // the second estimate waits out the retry pause
        $this->assertCount(1, $this->usdRows(), 'nothing is added or ended');
    }

    public function test_a_zero_or_garbled_rate_is_ignored(): void
    {
        Http::fake([self::FRANKFURTER => Http::sequence()->push('{"rate":0}')->push('{"rate":"soon"}')]);

        $this->assertSame('26.50000000', $this->estimateInUsd()->valuation['exchange_rate']);
        $this->assertCount(1, $this->usdRows());
    }

    public function test_a_rate_entered_for_today_is_used_without_asking_the_live_source(): void
    {
        ExchangeRate::where('currency', 'USD')->update(['effective_to' => '2026-11-19']);
        ExchangeRate::create(['currency' => 'USD', 'rate_to_zmw' => '25', 'effective_from' => '2026-11-20', 'source' => 'Bank of Zambia']);
        Http::fake();

        $this->assertSame('25.00000000', $this->estimateInUsd()->valuation['exchange_rate']);
        Http::assertNothingSent();
    }

    public function test_an_ended_rate_is_not_used_when_the_sources_fail(): void
    {
        ExchangeRate::where('currency', 'USD')->update(['effective_to' => '2026-11-19']);
        Http::fake([self::FRANKFURTER => Http::response('down', 503)]);

        $result = $this->estimateInUsd();

        $this->assertSame(EstimateStatus::Unsupported, $result->status);
    }
}
