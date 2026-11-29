<?php

namespace App\Http\Controllers;

use App\Enums\TradeDirection;
use App\Http\Requests\SelectProductRequest;
use App\Models\CatalogueItem;
use App\Services\Catalogue\ProductSelection;
use App\Services\Estimate\EstimateService;
use App\Services\Identification\ProductIdentificationService;
use Illuminate\Http\JsonResponse;

class SelectionController extends Controller
{
    /**
     * POST /api/selection – the trader confirms one catalogue item. Returns the item and the
     * inputs its rules need, so the trade-details form shows only those fields.
     */
    public function store(
        SelectProductRequest $request,
        ProductSelection $selection,
        EstimateService $estimates,
        ProductIdentificationService $identification,
    ): JsonResponse {
        $item = $request->item();
        $analysisId = $request->analysisId();

        if ($analysisId !== null) {
            $identification->recordConfirmation($analysisId, $item);
        }
        $selection->confirm($item, $analysisId);

        // The trader picks the direction on the next screen, so send the inputs for both.
        $inputs = fn (TradeDirection $direction) => [
            'required_inputs' => $this->required($estimates->requiredInputs($item, $direction), $item),
            // Only the inputs a rule's base uses (imports on CIF ask for freight and insurance; exports on FOB need neither).
            'optional_inputs' => $estimates->optionalInputs($item, $direction),
        ];
        $directions = [];
        foreach (TradeDirection::cases() as $direction) {
            $directions[$direction->value] = $inputs($direction);
        }

        return response()->json([
            'selected' => [
                'id' => $item->id,
                'name' => $item->display_name,
                'hs_code' => $item->tariffLine->hs_code,
                'official_description' => $item->tariffLine->official_description,
                'stat_unit' => $item->tariffLine->stat_unit->value,
            ],
            'default_direction' => TradeDirection::default()->value,
            'directions' => $directions,
        ] + $inputs(TradeDirection::default()));   // top-level copies for the default direction
    }

    /** @param array<string, string> $fields field => unit */
    private function required(array $fields, CatalogueItem $item): object
    {
        $required = [];
        foreach ($fields as $field => $unit) {
            $required[$field] = ['unit' => $unit, 'unit_label' => $item->tariffLine->stat_unit->label()];
        }

        return (object) $required;
    }
}
