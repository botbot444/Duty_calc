<?php

namespace App\Services\Identification;

use App\Enums\Language;
use App\Models\AiProductAnalysis;
use App\Models\CatalogueItem;
use App\Services\Catalogue\CatalogueSearchService;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Text and photo identification. The AI only re-ranks catalogue items that Laravel picked
 * as candidates; AiResponseValidator drops anything else. Neither flow selects an item:
 * both end at the same POST /api/selection step, then the same EstimateService.
 *
 * If the AI fails (timeout, bad JSON, wrong shape, status `error`), text identification
 * falls back to plain catalogue search, and photo identification asks the trader to type
 * the product name. The text route therefore never depends on the AI being up.
 */
class ProductIdentificationService
{
    private const SESSION_KEY = 'dutycalc.analyses';

    private const UPLOAD_DIR = 'identification-uploads';

    public const PHOTO_FAILED = "We couldn't identify this photo. Try typing the product name.";

    public const AI_UNAVAILABLE = 'Smart matching is not available right now, so these are plain search results.';

    public const HEADING_ONLY = 'These are all the products under the HS heading found in your photo.';

    public const PHOTO_UNAVAILABLE = 'Photo checking is not available right now. Type the product name instead.';

    /** The photo was understood (normalised_description says what it shows) but no catalogue item fits. */
    public const NOT_COVERED = "DutyCalc doesn't have rates for these goods yet. Try typing the product name, or browse the products we have.";

    public function __construct(
        private readonly IdentificationClient $client,
        private readonly AiResponseValidator $validator,
        private readonly HsClassifier $hsClassifier,
        private readonly HsSuggestionValidator $hsValidator,
        private readonly CatalogueSearchService $search,
        private readonly Session $session,
    ) {}

    /**
     * Search first; only search hits go to the AI. With no hits the trader is told so and can
     * browse the catalogue by category instead (GET /api/catalogue/browse).
     */
    public function identifyText(string $description, Language $language): IdentificationOutcome
    {
        $searchResults = $this->search->search($description, $language);
        $candidates = $searchResults !== []
            ? $this->itemsInOrder(array_column($searchResults, 'id'))
            : collect();

        $analysis = $this->newAnalysis('text', $language, $description, $candidates);

        if ($candidates->isEmpty()) {
            return $this->finish($analysis, 'no_match', aiUsed: false, results: []);
        }

        return $this->ask(
            $analysis,
            $this->payload('text', $language, $description, $candidates, [], null),
            fallbackResults: array_map(fn ($r) => $this->row($r['id'], null, null, $candidates), $searchResults),
            fallbackMessage: null,
        );
    }

    /**
     * Photo: first the HS heading step (which headings do these goods fall under?), then the
     * active catalogue items filed under those headings, ranked with the photo. The heading only
     * narrows the catalogue; the trader still confirms an item, and its tariff line gives the rates.
     *
     * If the heading step is unavailable or names no heading Laravel knows, the photo is ranked
     * against the whole catalogue (when small) or the search hits for the trader's words, or for
     * what the heading step saw in the photo.
     */
    public function identifyImage(UploadedFile $photo, ?string $description, Language $language): IdentificationOutcome
    {
        // Private disk, random file name; deleted in `finally` whatever happens.
        $path = Storage::disk('local')->putFile(self::UPLOAD_DIR, $photo);

        try {
            $imageRef = 'data:'.$photo->getMimeType().';base64,'.base64_encode(Storage::disk('local')->get($path));

            $hs = $this->headingsFromPhoto($imageRef, $description, $language);
            $underHeadings = $this->itemsUnderHeadings($hs['suggestions']);

            if ($underHeadings->isNotEmpty()) {
                return $this->rankUnderHeadings($hs, $underHeadings, $imageRef, $description, $language);
            }

            $candidates = $this->wholeCatalogueIfSmall();
            $words = $description ?? $hs['normalised_description'];
            if ($candidates->isEmpty() && $words !== null) {
                $candidates = $this->itemsInOrder(array_column($this->search->search($words, $language), 'id'));
            }

            $analysis = $this->newAnalysis('image', $language, $description, $candidates);
            $analysis->fill([
                'normalised_description' => $hs['normalised_description'],
                'dropped_ids' => $hs['dropped'],
                'manual_review' => $hs['manual_review'],
                'failure_reason' => $hs['failure'] !== null ? 'hs_step: '.$hs['failure'] : null,
            ]);

            if ($candidates->isEmpty()) {
                // A failed AI is not a bad photo, and recognised goods we have no rates for are not
                // an unreadable photo: say which, so the trader knows whether retaking it helps.
                return match (true) {
                    $hs['failure'] !== null => $this->finish($analysis, 'error', aiUsed: false, results: [], message: self::PHOTO_UNAVAILABLE),
                    $hs['normalised_description'] !== null => $this->finish($analysis, 'no_match', aiUsed: true, results: [], message: self::NOT_COVERED),
                    default => $this->finish($analysis, 'no_match', aiUsed: false, results: [], message: self::PHOTO_FAILED),
                };
            }

            return $this->ask(
                $analysis,
                $this->payload('image', $language, $description, $candidates, [], $imageRef),
                fallbackResults: [],
                fallbackMessage: self::PHOTO_FAILED,
            );
        } finally {
            Storage::disk('local')->delete($path);
        }
    }

    /**
     * Send the trader's answers back for re-ranking, with the same candidates and the earlier
     * description. At most `max_clarification_rounds` rounds; after that the current ranking
     * is returned without calling the AI again.
     *
     * @param  list<array{question: string, answer: string}>  $answers
     */
    public function clarify(int $analysisId, array $answers): IdentificationOutcome
    {
        $analysis = $this->analysisFromSession($analysisId);
        $candidates = $this->itemsInOrder(array_column($analysis->candidates_sent, 'id'));
        $current = array_map(fn ($r) => $this->row($r['id'], $r['label'], $r['reason'], $candidates), $analysis->ranked);

        if ($analysis->status !== 'needs_clarification' || $analysis->rounds >= $this->maxRounds()) {
            $status = $analysis->status === 'needs_clarification' ? ($current === [] ? 'no_match' : 'ok') : $analysis->status;

            return $this->finish($analysis, $status, aiUsed: false, results: $current);
        }

        $clarifications = [...$analysis->clarifications, ...array_map(
            fn (array $a) => ['question' => $a['question'], 'answer' => $a['answer'], 'round' => $analysis->rounds + 1],
            $answers
        )];
        $analysis->fill(['clarifications' => $clarifications, 'rounds' => $analysis->rounds + 1]);

        return $this->ask(
            $analysis,
            $this->payload(
                $analysis->input_type,
                Language::from($analysis->language),
                $analysis->description ?? $analysis->normalised_description,
                $candidates,
                array_map(fn ($c) => ['question' => $c['question'], 'answer' => $c['answer']], $clarifications),
                null,   // the photo was deleted after the first round
            ),
            fallbackResults: $current,
            fallbackMessage: null,
        );
    }

    /** Record which item the trader finally confirmed against the analysis that suggested it. */
    public function recordConfirmation(int $analysisId, CatalogueItem $item): void
    {
        $this->analysisFromSession($analysisId)->update(['confirmed_catalogue_item_id' => $item->id]);
    }

    public function belongsToSession(int $analysisId): bool
    {
        return in_array($analysisId, $this->session->get(self::SESSION_KEY, []), true);
    }

    // ---------------------------------------------------------------------

    /**
     * The HS heading step, validated. A failure or a malformed answer is not an error for the
     * trader: it just means no headings, and the photo takes the catalogue-ranking route.
     *
     * `failure` says why the step could not be used (null when it answered, or has no step at all).
     *
     * @return array{status: string, normalised_description: ?string, manual_review: bool, suggestions: list<array>, dropped: list<string>, failure: ?string}
     */
    private function headingsFromPhoto(string $imageRef, ?string $description, Language $language): array
    {
        $none = ['status' => 'error', 'normalised_description' => null, 'manual_review' => false, 'suggestions' => [], 'dropped' => []];

        try {
            return $this->hsValidator->validate($this->hsClassifier->classify([
                'image_ref' => $imageRef,
                'description' => $description,
                'language' => $language->value,
            ])) + ['failure' => null];
        } catch (IdentificationFailed $e) {
            return $none + ['failure' => $e->reason === 'not_supported' ? null : $e->reason];
        } catch (InvalidAiResponse $e) {
            return $none + ['failure' => 'invalid_response: '.mb_substr($e->getMessage(), 0, 60)];
        }
    }

    /**
     * Usable items under the suggested headings: heading by heading in the AI's order, items in
     * the suggested subheading first. At most `max_candidates` items.
     *
     * @param  list<array{heading: string, subheading: ?string}>  $suggestions
     * @return Collection<string, CatalogueItem>
     */
    private function itemsUnderHeadings(array $suggestions): Collection
    {
        $items = collect();
        foreach ($suggestions as $s) {
            $found = $this->usableItems()
                ->whereHas('tariffLine', fn ($q) => $q->where('hs_code', 'like', $s['heading'].'%'))
                ->get()
                ->sortBy(fn (CatalogueItem $i) => [
                    $s['subheading'] !== null && str_starts_with($i->tariffLine->hs_code, $s['subheading']) ? 0 : 1,
                    $i->tariffLine->hs_code,
                    $i->id,
                ]);
            foreach ($found as $item) {
                $items->put($item->id, $item);   // an item under two headings keeps its first place
            }
        }

        return $items->take((int) config('services.identification.max_candidates'));
    }

    /** Rank the items under the headings with the photo; one item needs no ranking call. */
    private function rankUnderHeadings(array $hs, Collection $candidates, string $imageRef, ?string $description, Language $language): IdentificationOutcome
    {
        $suggestions = array_map(fn (array $s) => $s + [
            'product_count' => $candidates->filter(fn (CatalogueItem $i) => str_starts_with($i->tariffLine->hs_code, $s['heading']))->count(),
        ], $hs['suggestions']);

        // Before (or without) the ranking: each item carries its heading's label and reason.
        $byHeading = [];
        foreach ($candidates as $item) {
            $s = collect($suggestions)->first(fn (array $s) => str_starts_with($item->tariffLine->hs_code, $s['heading']));
            $byHeading[] = ['id' => $item->id, 'label' => $s['label'], 'reason' => $s['reason']];
        }
        $headingRows = array_map(fn ($r) => $this->row($r['id'], $r['label'], $r['reason'], $candidates), $byHeading);

        $analysis = $this->newAnalysis('image', $language, $description, $candidates);
        $analysis->fill([
            'hs_suggestions' => $suggestions,
            'normalised_description' => $hs['normalised_description'],
            'manual_review' => $hs['manual_review'],
            'dropped_ids' => $hs['dropped'],
        ]);

        if ($candidates->count() === 1) {
            $analysis->ranked = $byHeading;

            return $this->finish($analysis, 'ok', aiUsed: true, results: $headingRows);
        }

        return $this->ask(
            $analysis,
            $this->payload('image', $language, $description, $candidates, [], $imageRef),
            fallbackResults: $headingRows,
            fallbackMessage: self::HEADING_ONLY,
        );
    }

    private function ask(AiProductAnalysis $analysis, array $payload, array $fallbackResults, ?string $fallbackMessage): IdentificationOutcome
    {
        $candidates = $this->itemsInOrder(array_column($payload['candidates'], 'id'));

        try {
            $response = $this->validator->validate($this->client->identify($payload), $candidates->keys()->all());
        } catch (IdentificationFailed $e) {
            return $this->fallBack($analysis, $e->reason, $fallbackResults, $fallbackMessage);
        } catch (InvalidAiResponse $e) {
            return $this->fallBack($analysis, 'invalid_response: '.mb_substr($e->getMessage(), 0, 70), $fallbackResults, $fallbackMessage);
        }

        if ($response->status === 'error') {
            return $this->fallBack($analysis, 'ai_error', $fallbackResults, $fallbackMessage);
        }

        $recognised = $analysis->input_type === 'image' ? $analysis->normalised_description : null;   // from the heading step
        $analysis->fill([
            'normalised_description' => $response->normalisedDescription ?? $analysis->normalised_description,
            'product_attributes' => $response->attributes,
            'ranked' => $response->ranked,
            'dropped_ids' => [...$analysis->dropped_ids ?? [], ...$response->droppedIds],
            'manual_review' => $analysis->manual_review || $response->manualReview,
            'failure_reason' => $this->hsStepFailure($analysis),
        ]);

        $results = array_map(fn ($r) => $this->row($r['id'], $r['label'], $r['reason'], $candidates), $response->ranked);

        // Out of clarification rounds: return the current ranking instead of another question.
        $status = $response->status;
        $questions = $response->clarificationQuestions;
        if ($status === 'needs_clarification' && $analysis->rounds >= $this->maxRounds()) {
            $status = $results === [] ? 'no_match' : 'ok';
            $questions = [];
        }

        return $this->finish(
            $analysis, $status, aiUsed: true, results: $results,
            questions: $questions,
            message: $status === 'no_match' && $analysis->input_type === 'image'
                ? ($recognised !== null ? self::NOT_COVERED : self::PHOTO_FAILED)
                : null,
        );
    }

    /** A failed photo heading step stays on record after the ranking that followed it. */
    private function hsStepFailure(AiProductAnalysis $analysis): ?string
    {
        $reason = (string) $analysis->failure_reason;

        return str_starts_with($reason, 'hs_step: ') ? strtok($reason, ';') : null;
    }

    private function fallBack(AiProductAnalysis $analysis, string $reason, array $results, ?string $message): IdentificationOutcome
    {
        $analysis->failure_reason = mb_substr(implode('; ', array_filter([$this->hsStepFailure($analysis), $reason])), 0, 100);

        return $this->finish(
            $analysis,
            $analysis->input_type === 'image' && $results === [] ? 'error' : 'fallback',
            aiUsed: false,
            results: $results,
            message: $message ?? ($results === [] ? null : self::AI_UNAVAILABLE),
        );
    }

    private function finish(AiProductAnalysis $analysis, string $status, bool $aiUsed, array $results, array $questions = [], ?string $message = null): IdentificationOutcome
    {
        $analysis->status = $status === 'fallback' || $status === 'error' ? 'fallback' : $status;
        $analysis->save();

        $ids = $this->session->get(self::SESSION_KEY, []);
        if (! in_array($analysis->id, $ids, true)) {
            $this->session->put(self::SESSION_KEY, array_slice([...$ids, $analysis->id], -20));
        }

        return new IdentificationOutcome(
            analysisId: $analysis->id,
            inputType: $analysis->input_type,
            status: $status,
            aiUsed: $aiUsed,
            results: $results,
            normalisedDescription: $analysis->normalised_description,
            clarificationQuestions: $questions,
            round: $analysis->rounds,
            maxRounds: $this->maxRounds(),
            manualReview: $analysis->manual_review,
            message: $message,
            hsSuggestions: $analysis->hs_suggestions ?? [],
        );
    }

    private function newAnalysis(string $type, Language $language, ?string $description, Collection $candidates): AiProductAnalysis
    {
        return new AiProductAnalysis([
            'input_type' => $type,
            'language' => $language->value,
            'description' => $description,
            'product_attributes' => [],
            'candidates_sent' => $candidates->map(fn (CatalogueItem $i) => $this->candidate($i))->values()->all(),
            'ranked' => [],
            'clarifications' => [],
            'dropped_ids' => [],
            'rounds' => 0,
            'manual_review' => false,
            'model_name' => $this->client->modelName(),
        ]);
    }

    private function payload(string $type, Language $language, ?string $description, Collection $candidates, array $clarifications, ?string $imageRef): array
    {
        return [
            'input_type' => $type,
            'description' => $description,
            'language' => $language->value,
            'image_ref' => $imageRef,
            'candidates' => $candidates->map(fn (CatalogueItem $i) => $this->candidate($i))->values()->all(),
            'clarifications' => $clarifications,
        ];
    }

    private function candidate(CatalogueItem $item): array
    {
        return [
            'id' => $item->id,
            'hs_code' => $item->tariffLine->hs_code,
            'description' => $item->display_name.': '.$item->tariffLine->official_description,
        ];
    }

    /** Same item fields as catalogue search, plus the AI's label and reason. */
    private function row(string $id, ?string $label, ?string $reason, Collection $items): array
    {
        $item = $items[$id] ?? CatalogueItem::with('tariffLine')->findOrFail($id);

        return [
            'id' => $item->id,
            'name' => $item->display_name,
            'hs_code' => $item->tariffLine->hs_code,
            'official_description' => $item->tariffLine->official_description,
            'stat_unit' => $item->tariffLine->stat_unit->value,
            'label' => $label,
            'reason' => $reason,
        ];
    }

    /** @return Collection<string, CatalogueItem> keyed by ID, in the given order, usable items only */
    private function itemsInOrder(array $ids): Collection
    {
        $items = $this->usableItems()->whereIn('id', $ids)->get()->keyBy('id');

        return collect($ids)->filter(fn ($id) => $items->has($id))->mapWithKeys(fn ($id) => [$id => $items[$id]]);
    }

    /** With a small catalogue (20–30 goods) the whole catalogue is the candidate list. */
    private function wholeCatalogueIfSmall(): Collection
    {
        $max = (int) config('services.identification.max_candidates');
        if ($this->usableItems()->count() > $max) {
            return collect();
        }

        return $this->usableItems()->orderBy('id')->get()->keyBy('id');
    }

    private function usableItems()
    {
        return CatalogueItem::active()->whereHas('tariffLine', fn ($q) => $q->inForce())->with('tariffLine');
    }

    private function analysisFromSession(int $analysisId): AiProductAnalysis
    {
        if (! $this->belongsToSession($analysisId)) {
            throw (new ModelNotFoundException)->setModel(AiProductAnalysis::class, [$analysisId]);
        }

        return AiProductAnalysis::findOrFail($analysisId);
    }

    private function maxRounds(): int
    {
        return (int) config('services.identification.max_clarification_rounds');
    }
}
