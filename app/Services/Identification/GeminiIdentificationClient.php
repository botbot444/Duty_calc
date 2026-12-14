<?php

namespace App\Services\Identification;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Identifies a product with Google Gemini (IDENTIFICATION_DRIVER=gemini), through the REST
 * generateContent endpoint. Same two jobs, prompts and answer shapes as the Claude driver
 * (IdentificationPrompts); AiResponseValidator and HsSuggestionValidator still decide what to trust.
 *
 * On Gemini's free tier Google may use what is sent (the photo and the trader's words) to
 * improve its products. The key comes from .env through config/services.php only and is
 * sent in the x-goog-api-key header, never in the URL.
 */
class GeminiIdentificationClient implements HsClassifier, IdentificationClient
{
    private const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta/models/';

    private const BLOCKED = ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'IMAGE_SAFETY', 'SPII', 'RECITATION'];

    public function __construct(private readonly array $config) {}

    public function identify(array $payload): mixed
    {
        $this->needKey();

        $candidates = array_values($payload['candidates'] ?? []);
        if ($candidates === []) {
            return IdentificationPrompts::NO_CANDIDATES;
        }

        $parts = [];
        if (! empty($payload['image_ref'])) {
            $parts[] = $this->imagePart((string) $payload['image_ref']);
        }
        $parts[] = ['text' => IdentificationPrompts::rankText($payload, $candidates)];

        return IdentificationPrompts::tidy($this->ask(
            IdentificationPrompts::RANK_SYSTEM, $parts, IdentificationPrompts::rankSchema(array_column($candidates, 'id'), nulls: false),
        ));
    }

    public function classify(array $payload): mixed
    {
        $this->needKey();
        if (empty($payload['image_ref'])) {
            return IdentificationPrompts::NO_HEADINGS;
        }

        $parts = [
            $this->imagePart((string) $payload['image_ref']),
            ['text' => IdentificationPrompts::headingsText($payload)],
        ];

        return IdentificationPrompts::tidy($this->ask(IdentificationPrompts::HS_SYSTEM, $parts, IdentificationPrompts::headingsSchema(nulls: false)));
    }

    public function modelName(): ?string
    {
        return $this->config['model'] ?? 'gemini-3.5-flash-lite';
    }

    private function needKey(): void
    {
        if (empty($this->config['key'])) {
            throw new IdentificationFailed('not_configured', 'GEMINI_API_KEY is not set');
        }
    }

    /** One structured-output request; returns the decoded JSON answer. */
    private function ask(string $system, array $parts, array $schema): array
    {
        $generation = [
            'responseMimeType' => 'application/json',
            'responseJsonSchema' => $schema,
            'maxOutputTokens' => 4000,
        ];
        if (! empty($this->config['thinking'])) {   // e.g. minimal / low; left to the model when unset
            $generation['thinkingConfig'] = ['thinkingLevel' => strtoupper((string) $this->config['thinking'])];
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->withHeaders(['x-goog-api-key' => (string) $this->config['key']])
                ->timeout((int) ($this->config['timeout'] ?? 30))
                // Ask again after a timeout, or when Google's servers are busy (503 is common on the free tier).
                ->retry(1 + (int) ($this->config['retries'] ?? 1), 800, fn (\Throwable $e) => $e instanceof ConnectionException
                    || ($e instanceof RequestException && in_array($e->response->status(), [500, 502, 503, 504], true)), throw: false)
                ->post(self::BASE_URL.rawurlencode((string) $this->modelName()).':generateContent', [
                    'systemInstruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['role' => 'user', 'parts' => $parts]],
                    'generationConfig' => $generation,
                ]);
        } catch (ConnectionException $e) {
            throw new IdentificationFailed('timeout', $e->getMessage(), $e);
        }

        if ($response->status() === 429) {
            throw new IdentificationFailed('rate_limited', 'Gemini free-tier limit reached');
        }
        if ($response->failed()) {
            throw new IdentificationFailed('http_'.$response->status(), mb_substr($response->body(), 0, 500));
        }

        $data = $response->json() ?? [];
        if (! empty($data['promptFeedback']['blockReason'])) {
            throw new IdentificationFailed('refusal', 'Gemini blocked the request: '.$data['promptFeedback']['blockReason']);
        }

        $candidate = $data['candidates'][0] ?? [];
        $finish = $candidate['finishReason'] ?? null;
        if (in_array($finish, self::BLOCKED, true)) {
            throw new IdentificationFailed('refusal', "Gemini stopped: {$finish}");
        }
        if ($finish === 'MAX_TOKENS') {
            throw new IdentificationFailed('truncated', 'the answer was cut off');
        }

        $text = '';
        foreach ($candidate['content']['parts'] ?? [] as $part) {
            if (empty($part['thought']) && is_string($part['text'] ?? null)) {
                $text .= $part['text'];
            }
        }

        $body = json_decode($text, true);
        if (! is_array($body)) {
            throw new IdentificationFailed('bad_json', json_last_error_msg());
        }

        return $body;
    }

    private function imagePart(string $imageRef): array
    {
        [$mediaType, $data] = IdentificationPrompts::image($imageRef);

        return ['inlineData' => ['mimeType' => $mediaType, 'data' => $data]];
    }
}
