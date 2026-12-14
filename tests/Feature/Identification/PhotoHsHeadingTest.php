<?php

namespace Tests\Feature\Identification;

use App\Models\AiProductAnalysis;
use App\Services\Identification\FakeHsClassifier;
use App\Services\Identification\FakeIdentificationClient;
use App\Services\Identification\HsClassifier;
use App\Services\Identification\IdentificationClient;
use App\Services\Identification\IdentificationFailed;
use App\Services\Identification\ProductIdentificationService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FullTextDatabase;
use Tests\Support\TariffFixtures;
use Tests\TestCase;

/**
 * Photo → HS heading → the catalogue products filed under it.
 *
 * The AI's heading is only a way to narrow the catalogue: Laravel keeps headings that exist in
 * the tariff data, lists the active products under them, and the trader still confirms one.
 * No rate ever comes from the AI.
 */
class PhotoHsHeadingTest extends TestCase
{
    use FullTextDatabase;
    use TariffFixtures;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const USABLE_ITEMS = 7;

    private FakeIdentificationClient $ai;

    private FakeHsClassifier $hs;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-11-20 10:00', 'Africa/Lusaka'));
        Storage::fake('local');
        $this->seedTariffFixtures();

        $this->ai = new FakeIdentificationClient;
        $this->hs = new FakeHsClassifier;
        $this->app->instance(IdentificationClient::class, $this->ai);
        $this->app->instance(HsClassifier::class, $this->hs);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function identifyImage(array $extra = [])
    {
        $photo = UploadedFile::fake()->createWithContent('photo.png', base64_decode(self::PNG));

        return $this->post('/api/identify/image', ['photo' => $photo] + $extra, ['Accept' => 'application/json']);
    }

    /** A classifier answer with the given suggestions. */
    private function headings(array $suggestions, array $extra = []): array
    {
        return $extra + ['status' => 'ok', 'normalised_description' => 'white sugar in a 2 kg bag',
            'hs_suggestions' => $suggestions, 'manual_review' => false];
    }

    public function test_the_heading_from_the_photo_lists_the_product_filed_under_it(): void
    {
        $this->hs->push($this->headings([
            ['heading' => '17.01', 'subheading' => '1701.99', 'label' => 'High', 'reason' => 'Bag printed "white sugar"'],
        ]));

        $response = $this->identifyImage(['lang' => 'bem'])
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('ai_used', true)
            ->assertJsonPath('normalised_description', 'white sugar in a 2 kg bag')
            ->assertJsonPath('count', 1)
            ->assertJsonPath('results.0.id', 'CAT-0004')
            ->assertJsonPath('results.0.hs_code', '17019900')
            ->assertJsonPath('results.0.label', 'High')
            ->assertJsonPath('hs_suggestions.0.heading', '1701')
            ->assertJsonPath('hs_suggestions.0.subheading', '170199')
            ->assertJsonPath('hs_suggestions.0.label', 'High')
            ->assertJsonPath('hs_suggestions.0.product_count', 1);

        $sent = $this->hs->calls[0];
        $this->assertStringStartsWith('data:image/png;base64,', $sent['image_ref']);
        $this->assertSame('bem', $sent['language']);
        $this->assertSame([], $this->ai->calls, 'one product under the heading needs no ranking call');

        $this->assertSame([], Storage::disk('local')->allFiles('identification-uploads'), 'the photo must be deleted');
        $analysis = AiProductAnalysis::find($response->json('analysis_id'));
        $this->assertSame('1701', $analysis->hs_suggestions[0]['heading']);
        $this->assertSame(['CAT-0004'], array_column($analysis->candidates_sent, 'id'));
        $this->assertStringNotContainsString('base64', json_encode($analysis->toArray()), 'no image data is stored');
    }

    public function test_several_products_under_the_heading_are_ranked_with_the_photo(): void
    {
        $this->hs->push($this->headings([['heading' => '6109', 'subheading' => null, 'label' => 'Medium', 'reason' => 'Knitted T-shirt']]));
        $this->ai->push(['status' => 'ok', 'normalised_description' => 'cotton vest', 'attributes' => [],
            'ranked' => [['id' => 'CAT-0002', 'label' => 'High'], ['id' => 'CAT-0001', 'label' => 'Low']],
            'clarification_questions' => [], 'manual_review' => false]);

        $this->identifyImage()
            ->assertOk()
            ->assertJsonPath('results.0.id', 'CAT-0002')
            ->assertJsonPath('results.1.id', 'CAT-0001')
            ->assertJsonPath('hs_suggestions.0.heading', '6109')
            ->assertJsonPath('hs_suggestions.0.product_count', 2);

        $sent = $this->ai->calls[0];
        $this->assertSame(['CAT-0001', 'CAT-0002'], array_column($sent['candidates'], 'id'), 'only active items under 61.09');
        $this->assertStringStartsWith('data:image/png;base64,', $sent['image_ref'], 'the ranking also sees the photo');
    }

    public function test_products_follow_the_order_of_the_suggested_headings(): void
    {
        $this->hs->push($this->headings([
            ['heading' => '1701', 'subheading' => null, 'label' => 'Medium', 'reason' => 'Looks like sugar'],
            ['heading' => '1006', 'subheading' => null, 'label' => 'Low', 'reason' => 'Could be rice'],
        ]));

        $this->identifyImage()->assertOk();

        $this->assertSame(['CAT-0004', 'CAT-0003'], array_column($this->ai->calls[0]['candidates'], 'id'));
    }

    public function test_codes_written_with_dots_or_eight_digits_are_read_as_heading_and_subheading(): void
    {
        $this->hs->push($this->headings([['heading' => '1701.99.00', 'subheading' => null, 'label' => 'High', 'reason' => 'x']]));

        $this->identifyImage()
            ->assertJsonPath('hs_suggestions.0.heading', '1701')
            ->assertJsonPath('hs_suggestions.0.subheading', '170199');
    }

    public function test_headings_not_in_the_tariff_data_are_dropped(): void
    {
        $this->hs->push($this->headings([
            ['heading' => '85.17', 'subheading' => null, 'label' => 'High', 'reason' => 'A phone'],
            ['heading' => 'abc', 'subheading' => null, 'label' => 'High', 'reason' => 'nonsense'],
            ['heading' => '17.01', 'subheading' => null, 'label' => 'Low', 'reason' => 'Maybe sugar'],
        ]));

        $response = $this->identifyImage()
            ->assertJsonCount(1, 'hs_suggestions')
            ->assertJsonPath('hs_suggestions.0.heading', '1701');

        $dropped = AiProductAnalysis::find($response->json('analysis_id'))->dropped_ids;
        $this->assertContains('HS 8517', $dropped);
        $this->assertContains('HS abc', $dropped);
    }

    public function test_with_no_known_heading_the_photo_goes_through_the_old_route(): void
    {
        $this->hs->push($this->headings([['heading' => '8517', 'subheading' => null, 'label' => 'High', 'reason' => 'A phone']]));

        $this->identifyImage()->assertOk()->assertJsonPath('hs_suggestions', []);

        $this->assertCount(self::USABLE_ITEMS, $this->ai->calls[0]['candidates'], 'small catalogue: every item, as before');
    }

    public function test_if_the_heading_step_fails_the_old_photo_route_still_works(): void
    {
        $this->hs->push(new IdentificationFailed('timeout'));

        $this->identifyImage()->assertOk()->assertJsonPath('status', 'ok')->assertJsonPath('hs_suggestions', []);

        $this->assertCount(self::USABLE_ITEMS, $this->ai->calls[0]['candidates']);
    }

    public function test_when_the_ai_is_down_and_nothing_else_matches_the_trader_is_told_so(): void
    {
        config(['services.identification.max_candidates' => 2]);   // too many items to send them all
        $this->hs->push(new IdentificationFailed('http_400', 'credit balance is too low'));

        $response = $this->identifyImage()
            ->assertOk()
            ->assertJsonPath('status', 'error')
            ->assertJsonPath('results', [])
            ->assertJsonPath('message', ProductIdentificationService::PHOTO_UNAVAILABLE);

        $this->assertSame('hs_step: http_400', AiProductAnalysis::find($response->json('analysis_id'))->failure_reason);
    }

    public function test_a_heading_step_failure_is_recorded_even_when_the_old_route_answers(): void
    {
        $this->hs->push(new IdentificationFailed('timeout'));

        $response = $this->identifyImage()->assertJsonPath('status', 'ok');

        $this->assertSame('hs_step: timeout', AiProductAnalysis::find($response->json('analysis_id'))->failure_reason);
    }

    public function test_goods_recognised_but_not_in_the_catalogue_are_named_as_not_covered(): void
    {
        config(['services.identification.max_candidates' => 2]);   // too many items to send them all
        $this->hs->push($this->headings(
            [['heading' => '84.71', 'subheading' => '8471.30', 'label' => 'High', 'reason' => 'A laptop']],
            ['normalised_description' => 'Dell laptop'],
        ));

        $this->identifyImage()
            ->assertOk()
            ->assertJsonPath('status', 'no_match')
            ->assertJsonPath('results', [])
            ->assertJsonPath('normalised_description', 'Dell laptop')
            ->assertJsonPath('message', ProductIdentificationService::NOT_COVERED);

        $this->assertSame([], $this->ai->calls, 'nothing to rank');
    }

    public function test_when_ranking_rejects_the_search_hits_the_goods_are_still_named(): void
    {
        config(['services.identification.max_candidates' => 2]);
        $this->hs->push($this->headings(
            [['heading' => '4820', 'subheading' => null, 'label' => 'High', 'reason' => 'A notebook']],
            ['normalised_description' => 'sugar'],   // the search hits sugar; the ranking rejects it
        ));
        $this->ai->push(['status' => 'no_match', 'normalised_description' => null, 'attributes' => [], 'ranked' => [],
            'clarification_questions' => [], 'manual_review' => false]);

        $this->identifyImage()
            ->assertJsonPath('status', 'no_match')
            ->assertJsonPath('normalised_description', 'sugar')
            ->assertJsonPath('message', ProductIdentificationService::NOT_COVERED);

        $this->assertSame(['CAT-0004'], array_column($this->ai->calls[0]['candidates'], 'id'));
    }

    public function test_an_unreadable_photo_still_asks_the_trader_to_type_the_name(): void
    {
        config(['services.identification.max_candidates' => 2]);
        $this->hs->push(['status' => 'no_match', 'normalised_description' => null, 'hs_suggestions' => [], 'manual_review' => false]);

        $this->identifyImage()
            ->assertJsonPath('status', 'no_match')
            ->assertJsonPath('normalised_description', null)
            ->assertJsonPath('message', ProductIdentificationService::PHOTO_FAILED);
    }

    public function test_a_malformed_heading_answer_is_ignored(): void
    {
        $this->hs->push('not an object');

        $this->identifyImage()->assertOk()->assertJsonPath('hs_suggestions', []);

        $this->assertCount(self::USABLE_ITEMS, $this->ai->calls[0]['candidates']);
    }

    public function test_if_ranking_fails_every_product_under_the_heading_is_still_listed(): void
    {
        $this->hs->push($this->headings([['heading' => '6109', 'subheading' => null, 'label' => 'Medium', 'reason' => 'T-shirt']]));
        $this->ai->push(new IdentificationFailed('timeout'));

        $this->identifyImage()
            ->assertOk()
            ->assertJsonPath('status', 'fallback')
            ->assertJsonPath('results.0.id', 'CAT-0001')
            ->assertJsonPath('results.1.id', 'CAT-0002')
            ->assertJsonPath('results.0.label', 'Medium')
            ->assertJsonPath('message', ProductIdentificationService::HEADING_ONLY);
    }

    public function test_the_trader_s_words_go_to_the_heading_step_too(): void
    {
        $this->hs->push($this->headings([['heading' => '1701', 'subheading' => null, 'label' => 'High', 'reason' => 'x']]));

        $this->identifyImage(['description' => 'sukari', 'lang' => 'sw']);

        $this->assertSame('sukari', $this->hs->calls[0]['description']);
        $this->assertSame('sw', $this->hs->calls[0]['language']);
    }

    public function test_a_manual_review_flag_from_the_heading_step_is_kept(): void
    {
        $this->hs->push($this->headings(
            [['heading' => '1701', 'subheading' => null, 'label' => 'High', 'reason' => 'x']],
            ['manual_review' => true],
        ));

        $this->identifyImage()->assertJsonPath('manual_review', true);
    }

    public function test_no_match_from_the_heading_step_uses_the_old_route(): void
    {
        $this->hs->push(['status' => 'no_match', 'normalised_description' => null, 'hs_suggestions' => [], 'manual_review' => false]);

        $this->identifyImage()->assertOk()->assertJsonPath('hs_suggestions', []);

        $this->assertCount(self::USABLE_ITEMS, $this->ai->calls[0]['candidates']);
    }
}
