<?php

namespace App\Services\Reporting;

use App\Support\Reporting\Calc;
use App\Support\Reporting\Facts;
use App\Support\Reporting\MetricsRepository;
use App\Support\Reporting\ReportQuery;

class ProfitService
{
    public function __construct(private readonly MetricsRepository $metrics) {}

    /** GET /profit → ProfitResponse (P&L waterfall plus per-ASIN contribution margin) */
    public function profit(ReportQuery $q): array
    {
        $cur = $this->metrics->byAsin($q->scope, $q->current);
        $prev = $this->metrics->byAsin($q->scope, $q->comparison);
        // The waterfall uses marketplace totals (imported when available); rows stay per ASIN
        $t = $this->metrics->totals($q->scope, $q->current);
        $tp = $q->comparison ? $this->metrics->totals($q->scope, $q->comparison) : null;

        $steps = [
            ['revenue', 'Revenue', $t['sales'], 'total'],
            ['referral_fees', 'Referral fees', $t['referralFees'], 'decrease'],
            ['fba_fees', 'FBA fees', $t['fbaFees'], 'decrease'],
            ['storage', 'Storage', $t['storage'], 'decrease'],
            ['ad_spend', 'Ad spend', $t['adSpend'], 'decrease'],
            ['refunds', 'Refunds', $t['refunds'], 'decrease'],
            ['cogs', 'COGS', $t['cogs'], 'decrease'],
            ['contribution_margin', 'Contribution margin', Facts::contribution($t), 'total'],
        ];

        $rows = [];
        foreach ($q->catalog->products as $p) {
            $f = $cur[$p->asin] ?? null;
            if (! $f || ($f['sales'] <= 0 && $f['adSpend'] <= 0)) {
                continue;
            }
            $pf = $prev[$p->asin] ?? null;
            $rows[] = [
                'asin' => $p->asin,
                'parentAsin' => $p->parent_asin,
                'title' => $p->title,
                'units' => (int) $f['units'],
                'revenue' => round($f['sales'], 2),
                'referralFees' => round($f['referralFees'], 2),
                'fbaFees' => round($f['fbaFees'], 2),
                'storage' => round($f['storage'], 2),
                'adSpend' => round($f['adSpend'], 2),
                'refunds' => round($f['refunds'], 2),
                'cogs' => round($f['cogs'], 2),
                'contributionMargin' => round(Facts::contribution($f), 2),
                'marginPct' => round(Facts::margin($f), 4),
                'marginPctChange' => $pf && $pf['sales'] ? round(Facts::margin($f) - Facts::margin($pf), 4) : null,
            ];
        }

        return [
            'period' => $q->periodContext(),
            'waterfall' => array_map(fn ($s) => ['key' => $s[0], 'label' => $s[1], 'value' => round($s[2], 2), 'kind' => $s[3]], $steps),
            'marginPct' => Calc::metric(Facts::margin($t), $tp ? Facts::margin($tp) : null, 4),
            'rows' => Calc::sortRows($rows, $q->sort, 'revenue'),
            'cogsCoverage' => $this->metrics->cogsCoverage($q->scope, $q->current),
        ];
    }
}
