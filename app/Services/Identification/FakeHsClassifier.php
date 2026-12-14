<?php

namespace App\Services\Identification;

/**
 * Stand-in for the HS heading step (IDENTIFICATION_DRIVER=fake). With nothing queued it answers
 * `no_match`, so photos take the catalogue-ranking route exactly as before. Tests queue answers
 * or failures and read back every payload.
 */
class FakeHsClassifier implements HsClassifier
{
    /** @var list<mixed|\Closure|IdentificationFailed> */
    private array $queue = [];

    /** @var list<array> payloads received, in order */
    public array $calls = [];

    public function push(mixed $response): static
    {
        $this->queue[] = $response;

        return $this;
    }

    public function classify(array $payload): mixed
    {
        $this->calls[] = $payload;
        $next = array_shift($this->queue);

        if ($next instanceof IdentificationFailed) {
            throw $next;
        }
        if ($next instanceof \Closure) {
            return $next($payload);
        }

        return $next ?? ['status' => 'no_match', 'normalised_description' => null, 'hs_suggestions' => [], 'manual_review' => false];
    }
}
