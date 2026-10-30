<?php

namespace App\Support\Import;

/** A spreadsheet cell holding a formula. Imports refuse these: only exported values are facts. */
final class FormulaValue
{
    public function __construct(public readonly string $formula, public readonly mixed $computed) {}
}
