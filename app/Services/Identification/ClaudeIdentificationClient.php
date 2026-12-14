<?php

namespace App\Services\Identification;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AnthropicException;
use Psr\Http\Client\ClientInterface;

/**
 * Identifies a product with Claude (IDENTIFICATION_DRIVER=claude): it looks at the photo
 * (or reads the trader's words) and ranks the catalogue items Laravel sent it, and for a
 * photo says which HS headings the goods fall under. Prompts and answer shapes are shared
 * with the other drivers (IdentificationPrompts).
 *
 * It returns the same JSON shape as the AI engineer's service (plan, section 8), so
 * AiResponseValidator still decides what to trust. Claude never sees a rate and can
 * only name the candidate IDs it was given (the schema's enum); Laravel checks them again.
 *
 * The API key comes from .env through config/services.php only.
 */
class ClaudeIdentificationClient implements HsClassifier, IdentificationClient
{
    public function __construct(
        private readonly array $config,
        private readonly ?ClientInterface $transport = null,
    ) {}

    public function identify(array $payload): mixed
    {
        $this->needKey();

        $candidates = array_values($payload['candidates'] ?? []);
        if ($candidates === []) {
            return IdentificationPrompts::NO_CANDIDATES;
        }

        $content = [];
        if (! empty($payload['image_ref'])) {
            $content[] = $this->imageBlock((string) $payload['image_ref']);
        }
        $content[] = ['type' => 'text', 'text' => IdentificationPrompts::rankText($payload, $candidates)];

        return IdentificationPrompts::tidy($this->ask(
            IdentificationPrompts::RANK_SYSTEM, $content, IdentificationPrompts::rankSchema(array_column($candidates, 'id')),
        ));
    }

    /** The HS heading step (HsClassifier): which headings the goods in the photo fall under. */
    public function classify(array $payload): mixed
    {
        $this->needKey();
        if (empty($payload['image_ref'])) {
            return IdentificationPrompts::NO_HEADINGS;
        }

        $content = [
            $this->imageBlock((string) $payload['image_ref']),
            ['type' => 'text', 'text' => IdentificationPrompts::headingsText($payload)],
        ];

        return IdentificationPrompts::tidy($this->ask(IdentificationPrompts::HS_SYSTEM, $content, IdentificationPrompts::headingsSchema()));
    }

    public function modelName(): ?string
    {
        return $this->config['model'] ?? 'claude-opus-5-5';
    }

    private function needKey(): void
    {
        if (empty($this->config['key'])) {
            throw new IdentificationFailed('not_configured', 'ANTHROPIC_API_KEY is not set');
        }
    }

    private function client(): Client
    {
        $options = [
            'timeout' => (float) ($this->config['timeout'] ?? 30),
            'maxRetries' => (int) ($this->config['retries'] ?? 1),
        ];
        if ($this->transport !== null) {
            $options['transporter'] = $this->transport;
        }

        return new Client(apiKey: (string) $this->config['key'], requestOptions: $options);
    }

    /** One structured-output request; returns the decoded JSON answer. */
    private function ask(string $system, array $content, array $schema): array
    {
        try {
            $message = $this->client()->beta->messages->create(
                model: $this->modelName(),
                maxTokens: 4000,
                system: $system,
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: [
                    'effort' => $this->config['effort'] ?? 'low',
                    'format' => ['type' => 'json_schema', 'schema' => $schema],
                ],
                fallbacks: 'default',
                betas: ['server-side-fallback-2026-07-01'],
            );
        } catch (APIConnectionException $e) {   // includes timeouts
            throw new IdentificationFailed('timeout', $e->getMessage(), $e);
        } catch (APIStatusException $e) {
            throw new IdentificationFailed('http_'.($e->status ?? 0), $e->getMessage(), $e);
        } catch (AnthropicException $e) {
            throw new IdentificationFailed('sdk_error', $e->getMessage(), $e);
        }

        if ($message->stopReason === 'refusal') {
            throw new IdentificationFailed('refusal', 'Claude declined to identify this input');
        }
        if ($message->stopReason === 'max_tokens') {
            throw new IdentificationFailed('truncated', 'the answer was cut off');
        }

        $text = '';
        foreach ($message->content as $block) {
            if (($block->type ?? null) === 'text') {
                $text = $block->text;   // the last text block holds the JSON answer
            }
        }

        $body = json_decode($text, true);
        if (! is_array($body)) {
            throw new IdentificationFailed('bad_json', json_last_error_msg());
        }

        return $body;
    }

    private function imageBlock(string $imageRef): array
    {
        [$mediaType, $data] = IdentificationPrompts::image($imageRef);

        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $mediaType, 'data' => $data]];
    }
}
