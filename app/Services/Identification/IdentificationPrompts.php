<?php

namespace App\Services\Identification;

/**
 * What every AI driver asks, and the answer shapes it asks for, so Claude and Gemini get the
 * same instructions and return the same contract. Drivers only differ in how they send it.
 *
 * Two jobs:
 *  - rank:     rank the catalogue items Laravel sent (IdentificationClient::identify)
 *  - headings: say which HS headings the goods in a photo fall under (HsClassifier::classify)
 */
final class IdentificationPrompts
{
    public const MEDIA_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public const LANGUAGES = ['en' => 'English', 'bem' => 'Bemba', 'sw' => 'Swahili'];

    public const RANK_SYSTEM = <<<'TXT'
        You identify goods for DutyCalc, a tool that estimates the Zambian border charges small-scale
        cross-border traders pay (routes between Zambia, DR Congo and Tanzania).

        You receive a photo of the goods, the trader's own words, or both, plus a numbered list of
        catalogue products. Rank only products from that list. Never invent an ID, an HS code or a rate.

        - status "ok": at least one product plausibly matches. Rank up to 3, best first.
        - label "High" only when the photo or words clearly show that exact product; "Medium" when it is
          likely but something the HS code depends on (material, processing, use) is not visible; else "Low".
        - status "needs_clarification": two or more products are close and one short question would
          decide it (for example "Is it cotton or polyester?"). Still rank them. At most 3 questions.
        - status "no_match": nothing in the list fits, the photo shows no goods, or it is unreadable.
        - manual_review: true when the goods look restricted or prohibited (drugs, weapons, wildlife
          products, minerals that need a permit) or the photo and the words contradict each other.

        Traders write in English, Bemba or Swahili (Zambian and Congolese), often mixed, with brand
        names used as everyday words (for example "Boom" for washing powder). Read labels printed on
        packaging. Write normalised_description, reasons and questions in the language you are told
        to use, in plain words a trader understands. Keep each reason under 20 words.
        TXT;

    public const HS_SYSTEM = <<<'TXT'
        You classify goods for DutyCalc, a tool that estimates the Zambian border charges small-scale
        cross-border traders pay (routes between Zambia, DR Congo and Tanzania).

        You receive a photo of the goods and sometimes the trader's own words. Say which Harmonized
        System (HS 2022) headings the goods fall under, as used in the Zambian customs tariff.

        - heading: the 4-digit HS heading, written like "17.01". Give up to 3, most likely first.
        - subheading: the 6-digit subheading, like "1701.99", only when the photo shows enough to
          decide it; otherwise leave it empty.
        - label "High" only when the photo or words clearly show goods of that heading; "Medium" when
          it is likely but something the heading depends on (material, processing, use) is not
          visible; else "Low".
        - status "no_match": the photo shows no goods, or it is unreadable.
        - manual_review: true when the goods look restricted or prohibited (drugs, weapons, wildlife
          products, minerals that need a permit) or the photo and the words contradict each other.

        Read labels printed on packaging. Traders write in English, Bemba or Swahili, often mixed,
        with brand names used as everyday words. Write normalised_description in plain English, a
        few words naming the goods as a shop would (for example "white sugar, 2 kg bags"); it is used
        to search the catalogue. Write each reason in the language you are told to use, under 20 words.
        Never give a duty or tax rate.
        TXT;

    public const NO_CANDIDATES = ['status' => 'no_match', 'normalised_description' => null, 'attributes' => [],
        'ranked' => [], 'clarification_questions' => [], 'manual_review' => false];

    public const NO_HEADINGS = ['status' => 'no_match', 'normalised_description' => null, 'hs_suggestions' => [], 'manual_review' => false];

    /** The user message for the rank job (the photo, if any, goes before it). */
    public static function rankText(array $payload, array $candidates): string
    {
        $language = self::LANGUAGES[$payload['language'] ?? 'en'] ?? 'English';
        $lines = ['Catalogue products (rank only these IDs):'];
        foreach ($candidates as $c) {
            $lines[] = "- {$c['id']}: {$c['description']} (HS {$c['hs_code']})";
        }
        $lines[] = '';
        $lines[] = ($payload['input_type'] ?? 'text') === 'image'
            ? 'The trader sent a photo of the goods (above).'
            : 'The trader typed a description and sent no photo.';
        $description = trim((string) ($payload['description'] ?? ''));
        $lines[] = $description !== '' ? "Trader's words: \"{$description}\"" : "Trader's words: (none)";
        foreach ($payload['clarifications'] ?? [] as $qa) {
            $lines[] = "Earlier question: \"{$qa['question']}\" Trader's answer: \"{$qa['answer']}\"";
        }
        $lines[] = '';
        $lines[] = "Write normalised_description, reasons and questions in {$language}.";

        return implode("\n", $lines);
    }

    /** The user message for the headings job (after the photo). */
    public static function headingsText(array $payload): string
    {
        $language = self::LANGUAGES[$payload['language'] ?? 'en'] ?? 'English';
        $description = trim((string) ($payload['description'] ?? ''));

        return implode("\n", [
            'The trader sent a photo of the goods (above).',
            $description !== '' ? "Trader's words: \"{$description}\"" : "Trader's words: (none)",
            '',
            "Write each reason in {$language}; write normalised_description in English.",
        ]);
    }

    /**
     * "data:image/png;base64,...." (what ProductIdentificationService sends) → [media type, base64 data].
     *
     * @return array{0: string, 1: string}
     */
    public static function image(string $imageRef): array
    {
        if (! preg_match('#^data:([a-z/+.-]+);base64,(.+)$#s', $imageRef, $m) || ! in_array($m[1], self::MEDIA_TYPES, true)) {
            throw new IdentificationFailed('bad_image', 'expected a base64 JPEG, PNG, WebP or GIF data URL');
        }

        return [$m[1], $m[2]];
    }

    /**
     * Answer schemas. $nulls: whether the AI may answer null (Claude) or uses "" for "none"
     * instead (Gemini); tidy() turns "" back into null either way.
     *
     * @param  list<string>  $ids  the candidate IDs: the only IDs the answer may name
     */
    public static function rankSchema(array $ids, bool $nulls = true): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['status', 'normalised_description', 'attributes', 'ranked', 'clarification_questions', 'manual_review'],
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['ok', 'no_match', 'needs_clarification']],
                'normalised_description' => ['type' => $nulls ? ['string', 'null'] : 'string'],
                'attributes' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['name', 'value'],
                        'properties' => ['name' => ['type' => 'string'], 'value' => ['type' => 'string']],
                    ],
                ],
                'ranked' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'label', 'reason'],
                        'properties' => [
                            'id' => ['type' => 'string', 'enum' => array_values($ids)],
                            'label' => ['type' => 'string', 'enum' => ['High', 'Medium', 'Low']],
                            'reason' => ['type' => 'string'],
                        ],
                    ],
                ],
                'clarification_questions' => ['type' => 'array', 'items' => ['type' => 'string']],
                'manual_review' => ['type' => 'boolean'],
            ],
        ];
    }

    public static function headingsSchema(bool $nulls = true): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['status', 'normalised_description', 'hs_suggestions', 'manual_review'],
            'properties' => [
                'status' => ['type' => 'string', 'enum' => ['ok', 'no_match']],
                'normalised_description' => ['type' => $nulls ? ['string', 'null'] : 'string'],
                'hs_suggestions' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['heading', 'subheading', 'label', 'reason'],
                        'properties' => [
                            'heading' => ['type' => 'string'],
                            'subheading' => ['type' => $nulls ? ['string', 'null'] : 'string'],
                            'label' => ['type' => 'string', 'enum' => ['High', 'Medium', 'Low']],
                            'reason' => ['type' => 'string'],
                        ],
                    ],
                ],
                'manual_review' => ['type' => 'boolean'],
            ],
        ];
    }

    /**
     * Back to the contract shape: attributes as an object (the schema lists name/value pairs),
     * and "" meaning none becomes null. AiResponseValidator / HsSuggestionValidator still decide
     * what to trust.
     */
    public static function tidy(array $body): array
    {
        if (array_key_exists('attributes', $body)) {
            $attributes = [];
            foreach ((array) $body['attributes'] as $pair) {
                if (is_array($pair) && is_string($pair['name'] ?? null) && is_string($pair['value'] ?? null)) {
                    $attributes[$pair['name']] = $pair['value'];
                }
            }
            $body['attributes'] = $attributes;
        }
        if (($body['normalised_description'] ?? null) === '') {
            $body['normalised_description'] = null;
        }
        if (is_array($body['hs_suggestions'] ?? null)) {
            foreach ($body['hs_suggestions'] as $i => $s) {
                if (is_array($s) && ($s['subheading'] ?? null) === '') {
                    $body['hs_suggestions'][$i]['subheading'] = null;
                }
            }
        }

        return $body;
    }
}
