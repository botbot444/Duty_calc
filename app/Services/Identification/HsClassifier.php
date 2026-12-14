<?php

namespace App\Services\Identification;

/**
 * The first step of photo identification: which HS headings the goods in the photo fall under.
 *
 * Laravel uses the answer only to narrow the catalogue (HsSuggestionValidator keeps headings
 * that exist in the tariff data). It never picks an item and never sets a rate: the trader
 * still confirms a catalogue item, whose own tariff line gives the rates.
 *
 * Request:  {image_ref, description, language}
 * Response: {status: ok|no_match, normalised_description,
 *            hs_suggestions: [{heading, subheading, label, reason}], manual_review}
 */
interface HsClassifier
{
    /**
     * @return mixed the decoded response body
     *
     * @throws IdentificationFailed on timeout, connection error, refusal or bad JSON
     */
    public function classify(array $payload): mixed;
}
