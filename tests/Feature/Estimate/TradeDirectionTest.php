<?php

namespace Tests\Feature\Estimate;

use App\Enums\EstimateStatus;
use App\Enums\TradeDirection;
use App\Services\Estimate\EstimateRequest;
use App\Services\Estimate\EstimateResult;
use App\Services\Estimate\EstimateService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/**
 * Imports into Zambia are the default; the route's direction decides which charges count.
 * The sugar fixture line carries both: import 40% or K5/kg + 16% VAT, export 5% or K0.10/kg.
 */
class TradeDirectionTest extends TestCase
{
    use RefreshDatabase;
    use TariffFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        config(['dutycalc.missing_freight_insurance' => 'zero']);
        $this->seedTariffFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function sugar(int $routeId): EstimateResult
    {
        return $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: 'CAT-0004',
            tradeRouteId: $routeId,
            currency: 'ZMW',
            declaredValue: '10000',
            quantity: '500',
        ));
    }

    public function test_imports_are_the_default_direction(): void
    {
        $this->assertSame(TradeDirection::Import, TradeDirection::default());
        $this->assertSame(TradeDirection::Import, $this->nakonde->direction());
        $this->assertSame(TradeDirection::Export, $this->kasumbalesa->direction());
        $this->assertNull($this->transit->direction());
    }

    public function test_an_import_route_charges_customs_duty_and_vat(): void
    {
        $result = $this->sugar($this->nakonde->id);

        // Duty: max(40% x 10,000 = 4,000; 5 x 500 = 2,500) = 4,000. VAT: 16% x (10,000 + 4,000) = 2,240.
        $this->assertSame(EstimateStatus::Estimated, $result->status);
        $this->assertSame(['customs_duty', 'vat'], array_map(fn ($l) => $l->taxType->value, $result->lineItems));
        $this->assertSame('6240.00', $result->total);
        $this->assertContains('Only charges in Zambia are shown. Charges in Tanzania are not included.', $result->assumptions);
    }

    public function test_an_export_route_charges_export_duty_only(): void
    {
        $result = $this->sugar($this->kasumbalesa->id);

        // max(5% x 10,000 = 500; 0.10 x 500 = 50) = 500.
        $this->assertSame(['export_duty'], array_map(fn ($l) => $l->taxType->value, $result->lineItems));
        $this->assertSame('500.00', $result->total);
        $this->assertContains('Only charges in Zambia are shown. Charges in DR Congo are not included.', $result->assumptions);
    }

    public function test_a_route_that_does_not_cross_the_zambian_border_is_unsupported(): void
    {
        $result = $this->sugar($this->transit->id);

        $this->assertSame(EstimateStatus::Unsupported, $result->status);
        $this->assertSame(['trade_route'], array_column($result->missing, 'item'));
    }

    public function test_a_missing_required_charge_refuses_only_its_own_direction(): void
    {
        // The phone charger fixture has import rates but no export duty.
        $charger = fn (int $routeId) => $this->app->make(EstimateService::class)->estimate(new EstimateRequest(
            catalogueItemId: 'CAT-0006', tradeRouteId: $routeId, currency: 'ZMW', declaredValue: '1000'));

        $this->assertSame(EstimateStatus::Estimated, $charger($this->nakonde->id)->status);
        $this->assertSame(EstimateStatus::Unsupported, $charger($this->kasumbalesa->id)->status);
    }

    public function test_the_selection_sends_the_inputs_for_both_directions(): void
    {
        $this->postJson('/api/selection', ['catalogue_item_id' => 'CAT-0004'])
            ->assertOk()
            ->assertJsonPath('default_direction', 'import')
            // Import duty is per kg too (K5/kg side), and CIF asks for freight and insurance.
            ->assertJsonPath('directions.import.required_inputs.quantity.unit', 'kg')
            ->assertJsonPath('directions.import.optional_inputs', ['freight', 'insurance'])
            ->assertJsonPath('directions.export.optional_inputs', [])
            ->assertJsonPath('optional_inputs', ['freight', 'insurance']);   // top level = the default direction
    }

    public function test_routes_carry_their_direction_and_skip_routes_that_do_not_cross_the_border(): void
    {
        $routes = collect($this->getJson('/api/routes')->assertOk()->assertJsonPath('default_direction', 'import')->json('routes'));

        $this->assertSame('import', $routes->firstWhere('border_post', 'Nakonde')['direction']);
        $this->assertSame('export', $routes->firstWhere('border_post', 'Kasumbalesa')['direction']);
        $this->assertNull($routes->firstWhere('border_post', 'Transit'));
    }

    public function test_the_trader_page_opens_on_imports(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('What are you bringing into Zambia?')
            ->assertSee('Bringing goods in')
            ->assertSee('Taking goods out')
            ->assertSee('data-direction="import" aria-pressed="true"', false)
            ->assertSee('data-direction="export" aria-pressed="false"', false);
    }
}
