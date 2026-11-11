<?php

namespace App\Services\Ask;

/**
 * Optional language model behind Ask the Data. The rule engine always computes the numbers
 * (tenant-scoped, permission-filtered); a model only words the answer from those numbers, so it
 * never queries the database and never sees another client's data.
 */
interface AskModel
{
    /** Whether a model is configured; false keeps the rule-based wording */
    public function enabled(): bool;

    /** Short engine name returned to the UI ("gpt-4.1-mini") */
    public function name(): string;

    /**
     * @param  array<string, mixed>  $grounding  the computed figures (period, scope, metrics, rows)
     * @return string|null the answer text, or null to fall back to the rule-based answer
     */
    public function answer(string $question, array $grounding): ?string;
}
