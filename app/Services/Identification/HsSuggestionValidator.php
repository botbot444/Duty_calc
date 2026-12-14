<?php

namespace App\Services\Identification;

use App\Models\TariffLine;

/**
 * Decides what to trust in an answer from the HS heading step (HsClassifier).
 *
 * - The body must be an object with status ok, no_match or error; anything else is InvalidAiResponse.
 * - Each suggestion's heading is read as digits: "17.01", "1701", "1701.99" and "1701.99.00" all
 *   give heading 1701; six or more digits also give subheading 170199. Eight-digit codes are
 *   never trusted as such: only the heading and subheading are used, to narrow the catalogue.
 * - A heading is kept only if a tariff line in force today sits under it. Others are dropped and
 *   reported as "HS 8517" (or "HS <what the AI wrote>" when it was not a code at all).
 * - At most 3 headings, in the AI's order, duplicates keep their first position.
 * - An unknown confidence label becomes "Low".
 */
class HsSuggestionValidator
{
    private const MAX_SUGGESTIONS = 3;

    private const MAX_TEXT = 500;

    /**
     * @return array{status: string, normalised_description: ?string, manual_review: bool,
     *               suggestions: list<array{heading: string, subheading: ?string, label: string, reason: ?string}>,
     *               dropped: list<string>}
     */
    public function validate(mixed $body): array
    {
        if (! is_array($body) || array_is_list($body)) {
            throw new InvalidAiResponse('response is not a JSON object');
        }

        $status = $body['status'] ?? null;
        if (! in_array($status, ['ok', 'no_match', 'error'], true)) {
            throw new InvalidAiResponse('unknown status: '.json_encode($status));
        }

        $suggestionsIn = $body['hs_suggestions'] ?? [];
        if (! is_array($suggestionsIn) || ! array_is_list($suggestionsIn)) {
            throw new InvalidAiResponse('hs_suggestions must be a list');
        }

        $read = [];
        $dropped = [];
        foreach ($suggestionsIn as $entry) {
            $written = is_array($entry) && is_scalar($entry['heading'] ?? null) ? (string) $entry['heading'] : null;
            $digits = $written === null ? '' : preg_replace('/\D/', '', $written);
            if (strlen($digits) < 4 || preg_match('/^\s*\d{2}\.?\d{2}([.\s]?\d{2}){0,2}\s*$/', $written) !== 1) {
                $dropped[] = 'HS '.($written ?? json_encode($entry));

                continue;
            }

            $heading = substr($digits, 0, 4);
            $subDigits = strlen($digits) >= 6 ? $digits : preg_replace('/\D/', '', (string) ($entry['subheading'] ?? ''));
            $subheading = strlen($subDigits) >= 6 && str_starts_with($subDigits, $heading) ? substr($subDigits, 0, 6) : null;

            if (isset($read[$heading])) {
                continue;
            }
            $label = $entry['label'] ?? null;
            $read[$heading] = [
                'heading' => $heading,
                'subheading' => $subheading,
                'label' => in_array($label, AiResponse::LABELS, true) ? $label : 'Low',
                'reason' => $this->text($entry['reason'] ?? null),
            ];
        }

        $suggestions = [];
        foreach ($read as $heading => $s) {
            $known = TariffLine::inForce()->where('hs_code', 'like', $heading.'%')->exists();
            if (! $known || count($suggestions) >= self::MAX_SUGGESTIONS) {
                $dropped[] = 'HS '.$heading;

                continue;
            }
            $suggestions[] = $s;
        }

        return [
            'status' => $status === 'ok' && $suggestions === [] ? 'no_match' : $status,
            'normalised_description' => $this->text($body['normalised_description'] ?? null),
            'manual_review' => ($body['manual_review'] ?? false) === true,
            'suggestions' => $suggestions,
            'dropped' => $dropped,
        ];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, self::MAX_TEXT) : null;
    }
}
