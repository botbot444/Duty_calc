<?php

namespace Tests\Feature\Identification;

use App\Services\Identification\GeminiIdentificationClient;
use App\Services\Identification\HsClassifier;
use App\Services\Identification\IdentificationClient;
use App\Services\Identification\IdentificationFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The Gemini driver against Http::fake(): no request ever leaves the machine.
 */
class GeminiIdentificationClientTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/gemini-test:generateContent';

    private function client(array $overrides = []): GeminiIdentificationClient
    {
        return new GeminiIdentificationClient($overrides + [
            'key' => 'test-key-not-real', 'model' => 'gemini-test', 'timeout' => 30, 'retries' => 0, 'thinking' => null,
        ]);
    }

    /** A generateContent reply whose text part holds $json. */
    private function reply(array|string $json, string $finish = 'STOP'): array
    {
        return ['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [
                ['text' => 'thinking…', 'thought' => true],
                ['text' => is_string($json) ? $json : json_encode($json)],
            ]],
            'finishReason' => $finish,
        ]], 'usageMetadata' => ['promptTokenCount' => 900, 'candidatesTokenCount' => 60]];
    }

    private function rankPayload(array $overrides = []): array
    {
        return $overrides + [
            'input_type' => 'image', 'description' => null, 'language' => 'en',
            'image_ref' => 'data:image/png;base64,'.self::PNG,
            'candidates' => [
                ['id' => 'CAT-2001', 'hs_code' => '11022000', 'description' => 'Maize meal (mealie meal)'],
                ['id' => 'CAT-2002', 'hs_code' => '11010000', 'description' => 'Wheat flour'],
            ],
            'clarifications' => [],
        ];
    }

    private function hsPayload(array $overrides = []): array
    {
        return $overrides + ['description' => null, 'language' => 'en', 'image_ref' => 'data:image/png;base64,'.self::PNG];
    }

    private function failure(callable $call): IdentificationFailed
    {
        try {
            $call();
        } catch (IdentificationFailed $e) {
            return $e;
        }
        $this->fail('Expected IdentificationFailed');
    }

    private function sentBody(): array
    {
        $body = null;
        Http::assertSent(function (Request $r) use (&$body) {
            $body = json_decode($r->body(), true);

            return true;
        });

        return $body;
    }

    public function test_the_heading_step_sends_the_photo_and_returns_the_suggestions(): void
    {
        Http::fake([self::URL => Http::response($this->reply([
            'status' => 'ok', 'normalised_description' => 'white sugar, 2 kg bags',
            'hs_suggestions' => [['heading' => '17.01', 'subheading' => '', 'label' => 'High', 'reason' => 'Bag says sugar']],
            'manual_review' => false,
        ]))]);

        $result = $this->client()->classify($this->hsPayload(['description' => 'sukari', 'language' => 'sw']));

        $this->assertSame('ok', $result['status']);
        $this->assertSame('17.01', $result['hs_suggestions'][0]['heading']);
        $this->assertNull($result['hs_suggestions'][0]['subheading'], 'an empty subheading means none');

        Http::assertSent(fn (Request $r) => $r->url() === self::URL
            && $r->hasHeader('x-goog-api-key', 'test-key-not-real')
            && ! str_contains($r->url(), 'test-key-not-real')
            && ! str_contains($r->body(), 'test-key-not-real'));

        $body = $this->sentBody();
        $this->assertStringContainsString('HS', $body['systemInstruction']['parts'][0]['text']);
        $parts = $body['contents'][0]['parts'];
        $this->assertSame(['mimeType' => 'image/png', 'data' => self::PNG], $parts[0]['inlineData']);
        $this->assertStringContainsString('sukari', $parts[1]['text']);
        $this->assertStringContainsString('Swahili', $parts[1]['text']);
        $this->assertSame('application/json', $body['generationConfig']['responseMimeType']);
        $schema = $body['generationConfig']['responseJsonSchema'];
        $this->assertSame('string', $schema['properties']['hs_suggestions']['items']['properties']['subheading']['type'], 'no null types for Gemini');
        $this->assertArrayNotHasKey('thinkingConfig', $body['generationConfig'], 'left to the model unless set');
    }

    public function test_ranking_sends_the_candidates_and_can_only_name_their_ids(): void
    {
        Http::fake([self::URL => Http::response($this->reply([
            'status' => 'ok', 'normalised_description' => '', 'attributes' => [['name' => 'packaging', 'value' => 'sack']],
            'ranked' => [['id' => 'CAT-2001', 'label' => 'High', 'reason' => 'Sack says mealie meal']],
            'clarification_questions' => [], 'manual_review' => false,
        ]))]);

        $result = $this->client()->identify($this->rankPayload());

        $this->assertSame(['packaging' => 'sack'], $result['attributes']);
        $this->assertNull($result['normalised_description']);
        $this->assertSame('CAT-2001', $result['ranked'][0]['id']);

        $body = $this->sentBody();
        $this->assertStringContainsString('CAT-2002', $body['contents'][0]['parts'][1]['text']);
        $this->assertSame(['CAT-2001', 'CAT-2002'],
            $body['generationConfig']['responseJsonSchema']['properties']['ranked']['items']['properties']['id']['enum']);
    }

    public function test_a_text_search_sends_no_image(): void
    {
        Http::fake([self::URL => Http::response($this->reply(['status' => 'no_match', 'normalised_description' => '',
            'attributes' => [], 'ranked' => [], 'clarification_questions' => [], 'manual_review' => false]))]);

        $this->client()->identify($this->rankPayload(['input_type' => 'text', 'image_ref' => null, 'description' => 'ubunga']));

        $parts = $this->sentBody()['contents'][0]['parts'];
        $this->assertCount(1, $parts);
        $this->assertStringContainsString('ubunga', $parts[0]['text']);
    }

    public function test_a_thinking_level_is_sent_when_set(): void
    {
        Http::fake([self::URL => Http::response($this->reply(['status' => 'no_match', 'normalised_description' => '', 'hs_suggestions' => [], 'manual_review' => false]))]);

        $this->client(['thinking' => 'low'])->classify($this->hsPayload());

        $this->assertSame(['thinkingLevel' => 'LOW'], $this->sentBody()['generationConfig']['thinkingConfig']);
    }

    public function test_nothing_to_send_means_no_match_without_a_request(): void
    {
        Http::fake();

        $this->assertSame('no_match', $this->client()->identify($this->rankPayload(['candidates' => []]))['status']);
        $this->assertSame('no_match', $this->client()->classify($this->hsPayload(['image_ref' => null]))['status']);
        Http::assertNothingSent();
    }

    public function test_a_missing_key_fails_without_a_request(): void
    {
        Http::fake();

        $this->assertSame('not_configured', $this->failure(fn () => $this->client(['key' => null])->classify($this->hsPayload()))->reason);
        Http::assertNothingSent();
    }

    public function test_the_free_tier_limit_is_reported_as_rate_limited(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 429, 'status' => 'RESOURCE_EXHAUSTED']], 429)]);

        $this->assertSame('rate_limited', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_a_busy_model_is_asked_again_once(): void
    {
        Http::fake([self::URL => Http::sequence()
            ->push(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503)
            ->push($this->reply(['status' => 'no_match', 'normalised_description' => '', 'hs_suggestions' => [], 'manual_review' => false]))]);

        $this->assertSame('no_match', $this->client(['retries' => 1])->classify($this->hsPayload())['status']);
        Http::assertSentCount(2);
    }

    public function test_a_model_still_busy_after_the_retry_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 503]], 503)]);

        $this->assertSame('http_503', $this->failure(fn () => $this->client(['retries' => 1])->classify($this->hsPayload()))->reason);
        Http::assertSentCount(2);
    }

    public function test_other_http_errors_are_failures(): void
    {
        Http::fake([self::URL => Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT']], 400)]);

        $this->assertSame('http_400', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_a_timeout_is_a_failure(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));

        $this->assertSame('timeout', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_a_blocked_photo_is_a_refusal(): void
    {
        Http::fake([self::URL => Http::response(['promptFeedback' => ['blockReason' => 'IMAGE_SAFETY']])]);

        $this->assertSame('refusal', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_a_safety_stop_is_a_refusal(): void
    {
        Http::fake([self::URL => Http::response($this->reply('', 'SAFETY'))]);

        $this->assertSame('refusal', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_a_cut_off_answer_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response($this->reply('{"status": "ok", "hs_sugg', 'MAX_TOKENS'))]);

        $this->assertSame('truncated', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_text_that_is_not_json_is_a_failure(): void
    {
        Http::fake([self::URL => Http::response($this->reply('Sure! It is sugar.'))]);

        $this->assertSame('bad_json', $this->failure(fn () => $this->client()->classify($this->hsPayload()))->reason);
    }

    public function test_the_gemini_driver_setting_picks_this_client_for_both_steps(): void
    {
        config(['services.identification.driver' => 'gemini', 'services.gemini.key' => 'test-key-not-real']);
        $this->app->forgetInstance(IdentificationClient::class);
        $this->app->forgetInstance(HsClassifier::class);

        $client = $this->app->make(IdentificationClient::class);

        $this->assertInstanceOf(GeminiIdentificationClient::class, $client);
        $this->assertSame($client, $this->app->make(HsClassifier::class));
        $this->assertSame(config('services.gemini.model'), $client->modelName());
    }
}
