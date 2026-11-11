<?php

namespace App\Support\Ask;

use App\Support\Reporting\DateRange;
use App\Support\Reporting\Period;

/**
 * Reads what a plain-English question asks for: which metrics, which marketplaces, which dates
 * and whether it wants a breakdown. Pure and deterministic, so it is unit-tested on its own.
 * Dates are relative to the anchor (the latest day with complete data), not the wall clock.
 */
final class QuestionParser
{
    /** Phrase → metric key (Scorecard keys). Longer phrases are matched and removed first. */
    private const METRICS = [
        '/\b(ppc|ad|ads|advertising)\s+(spend|cost|costs)\b|\bspend\b|\bspent\b/' => 'ppcSpend',
        '/\b(ppc|ad|ads|advertising|sponsored)\s+sales\b/' => 'ppcSales',
        '/\borganic(\s+sales)?\b/' => 'organicSales',
        '/\b(ppc|ad|ads)\s+orders\b/' => 'ppcOrders',
        '/\b(ppc|ad)\s+(sales\s+)?(share|%)|\bppc\s+sales\s+%/' => 'ppcShare',
        '/\btacos\b/' => 'tacos',
        '/\bacos\b/' => 'acos',
        '/\broas\b/' => 'roas',
        '/\bcpc\b|cost per click/' => 'cpc',
        '/\bctr\b|click[- ]through/' => 'ctr',
        '/\bcvr\b|conversion/' => 'cvr',
        '/\bclicks?\b/' => 'clicks',
        '/\bimpressions?\b/' => 'impressions',
        '/\brefunds?\b|\breturns?\b/' => 'refunds',
        '/\bmargins?\b/' => 'margin',
        '/\bprofits?\b|\bcontribution\b|\bearn(ed|ings)?\b/' => 'contribution',
        '/\bunits?\b/' => 'units',
        '/\borders?\b/' => 'orders',
        '/\bsessions?\b|\btraffic\b/' => 'sessions',
        '/\bsales\b|\brevenue\b|\bsold\b|\bturnover\b/' => 'sales',
    ];

    /** A bare "PPC" / "ads" question gets the core advertising metrics */
    public const PPC_SET = ['ppcSpend', 'ppcSales', 'acos', 'tacos'];

    /** "How are we doing?" */
    public const SUMMARY_SET = ['sales', 'units', 'ppcSpend', 'tacos', 'contribution'];

    private const MARKETPLACES = [
        'US' => '/\b(US|USA)\b|(?i:united states|\bamerica)/',
        'UK' => '/(?i:\buk\b|united kingdom|britain)|\bGB\b/',
        'CA' => '/\bCA\b|(?i:canada)/',
        'AU' => '/\bAU\b|(?i:australia)/',
    ];

    private const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

    /**
     * @param  list<string>  $clientMps  marketplaces the client sells in
     * @return array{metrics: list<string>, marketplaces: list<string>, range: ?DateRange, rangeLabel: ?string, breakdown: ?string}
     */
    public static function parse(string $question, string $anchor, array $clientMps): array
    {
        $t = ' '.mb_strtolower($question).' ';

        $metrics = [];
        $rest = $t;
        foreach (self::METRICS as $re => $key) {
            if (preg_match($re, $rest)) {
                $metrics[] = $key;
                $rest = preg_replace($re, ' ', $rest);
            }
        }
        if (! $metrics && preg_match('/\b(ppc|ads?|advertising|campaigns?)\b/', $t)) {
            $metrics = self::PPC_SET;
        }

        $mps = [];
        foreach (self::MARKETPLACES as $mp => $re) {
            // "us"/"ca"/"au" in lower case are ordinary words ("tell us"); only the codes in capitals count
            if (in_array($mp, $clientMps, true) && preg_match($re, $question)) {
                $mps[] = $mp;
            }
        }

        $breakdown = match (true) {
            (bool) preg_match('/\b(by|per|each|every|across|all)\s+(marketplace|market|country|countries|marketplaces|markets)\b/', $t),
            count($mps) > 1,
            preg_match('/\b(compare|comparison|vs\.?|versus)\b/', $t) && preg_match('/\bmarket(place)?s?\b|\bcountr(y|ies)\b/', $t) => 'marketplace',
            (bool) preg_match('/\b(daily|by day|per day|each day|day by day|trend|over time)\b/', $t) => 'day',
            default => null,
        };

        [$range, $label] = self::range($t, $anchor);

        return ['metrics' => array_values(array_unique($metrics)), 'marketplaces' => $mps, 'range' => $range, 'rangeLabel' => $label, 'breakdown' => $breakdown];
    }

    /** @return array{0: ?DateRange, 1: ?string} */
    public static function range(string $t, string $anchor): array
    {
        $y = (int) substr($anchor, 0, 4);
        $m0 = (int) substr($anchor, 5, 2) - 1;

        // Explicit dates: "2026-09-01 to 2026-09-30", "from 2026-09-01 - 2026-09-14"
        if (preg_match('/(\d{4}-\d{2}-\d{2})\s*(?:to|until|through|and|-|–)\s*(\d{4}-\d{2}-\d{2})/', $t, $mm) && self::valid($mm[1]) && self::valid($mm[2])) {
            [$a, $b] = $mm[1] <= $mm[2] ? [$mm[1], $mm[2]] : [$mm[2], $mm[1]];
            if (Period::daysBetween($a, $b) <= 1100) {
                return [new DateRange($a, $b), "$a to $b"];
            }
        }
        if (preg_match('/\bon\s+(\d{4}-\d{2}-\d{2})\b/', $t, $mm) && self::valid($mm[1])) {
            return [new DateRange($mm[1], $mm[1]), $mm[1]];
        }
        if (preg_match('/\b(yesterday|latest day|last day|today)\b/', $t)) {
            return [new DateRange($anchor, $anchor), "the latest day with data ($anchor)"];
        }
        if (preg_match('/\b(?:last|past|previous)\s+(\d{1,4})\s+(day|days|week|weeks|month|months)\b/', $t, $mm)) {
            $n = (int) $mm[1];
            $days = match (true) {
                str_starts_with($mm[2], 'week') => $n * 7,
                str_starts_with($mm[2], 'month') => $n * 30,
                default => $n,
            };
            $days = max(1, min($days, 1100));

            return [new DateRange(Period::addDays($anchor, -($days - 1)), $anchor), "the last $n {$mm[2]}"];
        }
        if (preg_match('/\b(this|current)\s+month\b|\bmonth[- ]to[- ]date\b|\bmtd\b/', $t)) {
            return [new DateRange(Period::ymd($y, $m0, 1), $anchor), 'month to date'];
        }
        if (preg_match('/\b(last|previous|past)\s+month\b/', $t)) {
            return [new DateRange(Period::ymd($y, $m0 - 1, 1), Period::lastDayOfMonth($y, $m0 - 1)), 'last month'];
        }
        if (preg_match('/\b(this|current)\s+week\b|\bweek[- ]to[- ]date\b/', $t)) {
            return [Period::resolve('week', $anchor), 'the latest complete week'];
        }
        if (preg_match('/\b(last|previous|past)\s+week\b/', $t)) {
            return [Period::resolve('week', $anchor), 'the latest complete week'];
        }
        if (preg_match('/\b(this|current)\s+year\b|\bytd\b|\byear[- ]to[- ]date\b/', $t)) {
            return [new DateRange(Period::ymd($y, 0, 1), $anchor), 'year to date'];
        }
        if (preg_match('/\bq([1-4])(?:\s+(\d{4}))?\b/', $t, $mm)) {
            $qy = isset($mm[2]) ? (int) $mm[2] : $y;
            $start = ((int) $mm[1] - 1) * 3;
            if (! isset($mm[2]) && Period::ymd($qy, $start, 1) > $anchor) {
                $qy--;
            }

            return [new DateRange(Period::ymd($qy, $start, 1), Period::lastDayOfMonth($qy, $start + 2)), 'Q'.$mm[1].' '.$qy];
        }
        // "in September", "sep 2026"
        $short = array_map(fn ($n) => substr($n, 0, 3), self::MONTHS);
        $names = implode('|', array_merge(self::MONTHS, array_diff($short, ['may'])));
        if (preg_match('/\b('.$names.')\b\.?(?:\s+(\d{4}))?/', $t, $mm)
            && ! preg_match('/\bmay\s+(i|we|you)\b/', $t)) {
            $mi = array_search(substr($mm[1], 0, 3), $short, true);
            $my = isset($mm[2]) ? (int) $mm[2] : $y;
            if (! isset($mm[2]) && Period::ymd($my, $mi, 1) > $anchor) {
                $my--;
            }
            $to = Period::lastDayOfMonth($my, $mi);

            return [new DateRange(Period::ymd($my, $mi, 1), min($to, $anchor)), ucfirst(self::MONTHS[$mi]).' '.$my];
        }

        return [null, null];
    }

    private static function valid(string $d): bool
    {
        [$yy, $mm, $dd] = array_map('intval', explode('-', $d));

        return checkdate($mm, $dd, $yy);
    }
}
