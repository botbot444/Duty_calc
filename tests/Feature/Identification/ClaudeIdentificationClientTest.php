<?php

namespace Tests\Feature\Identification;

use App\Services\Identification\ClaudeIdentificationClient;
use App\Services\Identification\IdentificationClient;
use App\Services\Identification\IdentificationFailed;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Tests\TestCase;

/**
 * The Claude driver, through the real Anthropic SDK but a fake HTTP transport:
 * no request ever leaves the machine.
 */
class ClaudeIdentificationClientTest extends TestCase
{
    /** A tiny PNG, base64 (1x1 pixel). */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private function transport(array|\Closure ...$responses): ClientInterface
    {
        return new class($responses) implements ClientInterface
        {
            /** @var list<RequestInterface> */
            public array $requests = [];

            public function __construct(private array $responses) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->requests[] = $request;
                $next = array_shift($this->responses) ?? [500, ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'no more']]];
                [$status, $body] = $next;

                return new Response($status, ['Content-Type' => 'application/json', 'request-id' => 'req_test'], json_encode($body));
            }
        };
    }

    /** A Messages API reply whose text block holds $json. */
    private function reply(array|string $json, string $stopReason = 'end_turn'): array
    {
        return [200, [
            'id' => 'msg_test', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-opus-5-5',
            'content' => [['type' => 'text', 'text' => is_string($json) ? $json : json_encode($json)]],
            'stop_reason' => $stopReason, 'stop_sequence' => null,
            'usage' => ['input_tokens' => 1200, 'output_tokens' => 80],
        ]];
    }

    private function client(ClientInterface $transport, array $overrides = []): ClaudeIdentificationClient
    {
        return new ClaudeIdentificationClient($overrides + [
            'key' => 'test-key-not-real', 'model' => 'claude-opus-5-5', 'effort' => 'low', 'timeout' => 30, 'retries' => 0,
        ], $transport);
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'input_type' => 'image',
            'description' => null,
            'language' => 'en',
            'image_ref' => 'data:image/png;base64,'.self::PNG,
            'candidates' => [
                ['id' => 'CAT-2001', 'hs_code' => '11022000', 'description' => 'Maize meal (mealie meal)'],
                ['id' => 'CAT-2002', 'hs_code' => '11010000', 'description' => 'Wheat flour'],
            ],
            'clarifications' => [],
        ];
    }

    private function body(ClientInterface $transport, int $i = 0): array
    {
        return json_decode((string) $transport->requests[$i]->getBody(), true);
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

    public function test_it_sends_the_photo_and_candidates_and_returns_the_contract_shape(): void
    {
        $transport = $this->transport($this->reply([
            'status' => 'ok',
            'normalised_description' => '25 kg sacks of white maize meal',
            'attributes' => [['name' => 'packaging', 'value' => 'sack']],
            'ranked' => [
                ['id' => 'CAT-2001', 'label' => 'High', 'reason' => 'Sack printed "Breakfast mealie meal"'],
                ['id' => 'CAT-2002', 'label' => 'Low', 'reason' => 'Also a flour'],
            ],
            'clarification_questions' => [],
            'manual_review' => false,
        ]));

        $result = $this->client($transport)->identify($this->payload());

        $this->assertSame('ok', $result['status']);
        $this->assertSame(['packaging' => 'sack'], $result['attributes']);
        $this->assertSame('CAT-2001', $result['ranked'][0]['id']);

        $request = $transport->requests[0];
        $body = $this->body($transport);
        $this->assertStringEndsWith('/v1/messages', $request->getUri()->getPath());
        $this->assertSame('Bearer test-key-not-real', $request->getHeaderLine('Authorization'));
        $this->assertStringNotContainsString('test-key-not-real', (string) $request->getBody());
        $this->assertStringContainsString('server-side-fallback-2026-07-01', $request->getHeaderLine('anthropic-beta'));
        $this->assertSame('default', $body['fallbacks']);
        $this->assertSame('claude-opus-5-5', $body['model']);
        $this->assertSame('low', $body['output_config']['effort']);

        $content = $body['messages'][0]['content'];
        $this->assertSame('image', $content[0]['type']);
        $this->assertSame(['type' => 'base64', 'media_type' => 'image/png', 'data' => self::PNG], $content[0]['source']);
        $this->assertStringContainsString('CAT-2001', $content[1]['text']);
        $this->assertStringContainsString('Wheat flour', $content[1]['text']);

        // The answer can only name the IDs Laravel sent.
        $schema = $body['output_config']['format']['schema'];
        $this->assertSame(['CAT-2001', 'CAT-2002'], $schema['properties']['ranked']['items']['properties']['id']['enum']);
    }

    public function test_a_text_search_sends_no_image_and_passes_language_and_clarifications(): void
    {
        $transport = $this->transport($this->reply(['status' => 'no_match', 'normalised_description' => null, 'attributes' => [],
            'ranked' => [], 'clarification_questions' => [], 'manual_review' => false]));

        $this->client($transport)->identify($this->payload([
            'input_type' => 'text', 'description' => 'ubunga', 'language' => 'bem', 'image_ref' => null,
            'clarifications' => [['question' => 'Is it maize or wheat?', 'answer' => 'maize']],
        ]));

        $content = $this->body($transport)['messages'][0]['content'];
        $this->assertCount(1, $content);
        $this->assertSame('text', $content[0]['type']);
        $this->assertStringContainsString('ubunga', $content[0]['text']);
        $this->assertStringContainsString('Bemba', $content[0]['text']);
        $this->assertStringContainsString('Is it maize or wheat?', $content[0]['text']);
    }

    public function test_no_candidates_means_no_match_without_calling_claude(): void
    {
        $transport = $this->transport();

        $result = $this->client($transport)->identify($this->payload(['candidates' => []]));

        $this->assertSame('no_match', $result['status']);
        $this->assertSame([], $transport->requests);
    }

    public function test_a_refusal_is_a_failure(): void
    {
        $transport = $this->transport($this->reply('', 'refusal'));

        $this->assertSame('refusal', $this->failure(fn () => $this->client($transport)->identify($this->payload()))->reason);
    }

    public function test_a_cut_off_answer_is_a_failure(): void
    {
        $transport = $this->transport($this->reply('{"status": "ok", "ranked": [', 'max_tokens'));

        $this->assertSame('truncated', $this->failure(fn () => $this->client($transport)->identify($this->payload()))->reason);
    }

    public function test_text_that_is_not_json_is_a_failure(): void
    {
        $transport = $this->transport($this->reply('It looks like maize meal.'));

        $this->assertSame('bad_json', $this->failure(fn () => $this->client($transport)->identify($this->payload()))->reason);
    }

    public function test_a_server_error_is_a_failure(): void
    {
        $transport = $this->transport([500, ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'oops']]]);

        $this->assertSame('http_500', $this->failure(fn () => $this->client($transport)->identify($this->payload()))->reason);
    }

    public function test_a_photo_that_is_not_a_supported_image_fails_without_any_request(): void
    {
        $transport = $this->transport();

        $e = $this->failure(fn () => $this->client($transport)->identify($this->payload(['image_ref' => 'data:image/heic;base64,AAAA'])));

        $this->assertSame('bad_image', $e->reason);
        $this->assertSame([], $transport->requests);
    }

    public function test_a_missing_key_fails_without_any_request(): void
    {
        $transport = $this->transport();

        $e = $this->failure(fn () => $this->client($transport, ['key' => null])->identify($this->payload()));

        $this->assertSame('not_configured', $e->reason);
        $this->assertSame([], $transport->requests);
    }

    public function test_the_claude_driver_setting_picks_this_client(): void
    {
        config(['services.identification.driver' => 'claude', 'services.anthropic.key' => 'test-key-not-real']);
        $this->app->forgetInstance(IdentificationClient::class);

        $client = $this->app->make(IdentificationClient::class);

        $this->assertInstanceOf(ClaudeIdentificationClient::class, $client);
        $this->assertSame('claude-opus-5-5', $client->modelName());
    }

    // --- HS heading step -------------------------------------------------------

    private function hsPayload(array $overrides = []): array
    {
        return $overrides + [
            'description' => null,
            'language' => 'en',
            'image_ref' => 'data:image/png;base64,'.self::PNG,
        ];
    }

    public function test_the_heading_step_sends_the_photo_and_returns_the_suggestions(): void
    {
        $transport = $this->transport($this->reply([
            'status' => 'ok',
            'normalised_description' => 'white sugar in 2 kg bags',
            'hs_suggestions' => [
                ['heading' => '17.01', 'subheading' => '1701.99', 'label' => 'High', 'reason' => 'Bag printed "white sugar"'],
            ],
            'manual_review' => false,
        ]));

        $result = $this->client($transport)->classify($this->hsPayload(['description' => 'sukari', 'language' => 'sw']));

        $this->assertSame('ok', $result['status']);
        $this->assertSame('17.01', $result['hs_suggestions'][0]['heading']);

        $body = $this->body($transport);
        $this->assertSame('default', $body['fallbacks']);
        $content = $body['messages'][0]['content'];
        $this->assertSame('image', $content[0]['type']);
        $this->assertStringContainsString('sukari', $content[1]['text']);
        $this->assertStringContainsString('Swahili', $content[1]['text']);
        $this->assertStringContainsString('HS', $body['system']);
        $this->assertStringNotContainsString('rate', strtolower($content[1]['text']), 'no rates are sent');

        $schema = $body['output_config']['format']['schema'];
        $this->assertSame(['status', 'normalised_description', 'hs_suggestions', 'manual_review'], $schema['required']);
    }

    public function test_the_heading_step_needs_a_photo_or_words(): void
    {
        $transport = $this->transport();

        $result = $this->client($transport)->classify($this->hsPayload(['image_ref' => null]));

        $this->assertSame('no_match', $result['status']);
        $this->assertSame([], $transport->requests);
    }

    public function test_a_refused_heading_step_is_a_failure(): void
    {
        $transport = $this->transport($this->reply('', 'refusal'));

        $this->assertSame('refusal', $this->failure(fn () => $this->client($transport)->classify($this->hsPayload()))->reason);
    }

    public function test_the_claude_driver_also_answers_the_heading_step(): void
    {
        config(['services.identification.driver' => 'claude', 'services.anthropic.key' => 'test-key-not-real']);
        $this->app->forgetInstance(\App\Services\Identification\HsClassifier::class);

        $this->assertInstanceOf(ClaudeIdentificationClient::class, $this->app->make(\App\Services\Identification\HsClassifier::class));
    }
}
