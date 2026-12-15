<?php

/*
 * DutyCalc engine settings. None of these is a tax rate: rates only ever come from
 * tariff_rules. These settings decide which charges are estimated and how the engine
 * behaves when inputs are missing.
 */
return [

    // Bump when the calculation logic changes; every saved estimate records it.
    // 2.0.0: export pivot (valuation from base components, display currency).
    // 2.1.0: charges follow the route's direction (imports by default, exports as an option).
    // 2.2.0: surtax on imports, where a line has a surtax rate.
    'engine_version' => '2.2.0',

    // Saved estimates are deleted after this many days (estimates:prune, phase B5).
    'estimate_retention_days' => 90,

    // The country whose charges DutyCalc estimates. A route into it is an import (App\Enums\TradeDirection),
    // a route out of it an export. Charges in the other country are never included.
    'home_country' => 'ZM',

    // The direction the trader screens open on. Traders can switch to the other one.
    'default_direction' => 'import',

    /*
     * The charges estimated in each direction; rules of other tax types on a line are ignored.
     *
     * `required`: charges every supported tariff line must have in force. If one is missing the
     * result is `unsupported`, so a gap in the data never shows as a lower estimate. A charge
     * that does not apply must be entered as a 0% rule with its source, not left out.
     * Excise and surtax are charged when a line has them, but most lines have none, so they are not
     * required. Surtax rates are entered for the named goods only, not the rest of the tariff book
     * (data/extracted/surtax-*).
     */
    'charges' => [
        'import' => [
            'charged' => ['customs_duty', 'excise', 'surtax', 'vat'],
            'required' => ['customs_duty', 'vat'],
        ],
        'export' => [
            'charged' => ['export_duty'],
            'required' => ['export_duty'],
        ],
    ],

    /*
     * Second currency the result is shown in, converted from the ZMW figures at the rate in
     * force today. Null shows ZMW only. With no rate in force the result is still given in ZMW.
     */
    'display_currency' => env('DUTYCALC_DISPLAY_CURRENCY', 'USD'),

    /*
     * What to do when a rule's base needs freight or insurance and the trader leaves it blank.
     * Still to be agreed from ZRA guidance (EXPORT_PLAN.md, Q1).
     *   'zero'       – count it as K0.00 and record that in the estimate's assumptions
     *   'incomplete' – refuse to estimate and ask for the value
     */
    'missing_freight_insurance' => env('DUTYCALC_MISSING_FREIGHT_INSURANCE', 'zero'),

    'disclaimer' => 'This is an estimate only, not an official ZRA assessment. '
        .'The amount charged at the border may differ. Check with ZRA or a clearing agent before you travel.',
];
