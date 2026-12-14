<?php

namespace App\Services\Identification;

/**
 * For drivers without an HS heading step (IDENTIFICATION_DRIVER=http: the AI engineer's
 * service only ranks catalogue IDs). Photos then take the catalogue-ranking route.
 */
class NoHsClassifier implements HsClassifier
{
    public function classify(array $payload): mixed
    {
        throw new IdentificationFailed('not_supported', 'this identification driver has no HS heading step');
    }
}
