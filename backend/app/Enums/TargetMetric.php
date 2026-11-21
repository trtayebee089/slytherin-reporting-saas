<?php

namespace App\Enums;

use App\Models\User;
use App\Support\Reporting\Facts;

/**
 * Metrics a target can be set for. Actuals come from the reporting engine's facts with its
 * canonical formulas (App\Support\Reporting\Facts), so a target page never disagrees with the
 * Sales, Advertising or Profit pages.
 */
enum TargetMetric: string
{
    case Sales = 'sales';
    case Units = 'units';
    case Orders = 'orders';
    case AdSpend = 'adSpend';
    case AdSales = 'adSales';
    case Acos = 'acos';
    case Tacos = 'tacos';
    case NetProfit = 'netProfit';

    public function label(): string
    {
        return match ($this) {
            self::Sales => 'Sales revenue',
            self::Units => 'Units sold',
            self::Orders => 'Orders',
            self::AdSpend => 'Ad spend',
            self::AdSales => 'Ad sales',
            self::Acos => 'ACOS',
            self::Tacos => 'TACoS',
            self::NetProfit => 'Net profit',
        };
    }

    /** money | count | ratio (ratios are fractions: 0.25 = 25 %) */
    public function kind(): string
    {
        return match ($this) {
            self::Sales, self::AdSpend, self::AdSales, self::NetProfit => 'money',
            self::Units, self::Orders => 'count',
            self::Acos, self::Tacos => 'ratio',
        };
    }

    public function isRatio(): bool
    {
        return $this->kind() === 'ratio';
    }

    /**
     * higher: more is better (sales, profit…); lower: less is better (ACOS, TACoS);
     * budget: closest to the target is best (ad spend is a budget, not a goal to beat).
     */
    public function direction(): string
    {
        return match ($this) {
            self::Acos, self::Tacos => 'lower',
            self::AdSpend => 'budget',
            default => 'higher',
        };
    }

    /** Ratios: the additive metrics they are computed from [numerator, denominator] */
    public function ratioParts(): ?array
    {
        return match ($this) {
            self::Acos => [self::AdSpend, self::AdSales],
            self::Tacos => [self::AdSpend, self::Sales],
            default => null,
        };
    }

    /** Net profit can be planned as a loss; every other target is non-negative */
    public function allowsNegative(): bool
    {
        return $this === self::NetProfit;
    }

    /** Extra permission needed to see or plan this metric (profit data is internal) */
    public function requires(): ?Permission
    {
        return $this === self::NetProfit ? Permission::ProfitView : null;
    }

    /**
     * Value of an additive metric from reporting facts. Net profit is the Profit page's
     * contribution margin: sales − referral − FBA − storage − ad spend − refunds − COGS.
     *
     * @param  array<string, float>  $facts
     */
    public function fromFacts(array $facts): float
    {
        return match ($this) {
            self::Sales => $facts['sales'],
            self::Units => $facts['units'],
            self::Orders => $facts['orders'],
            self::AdSpend => $facts['adSpend'],
            self::AdSales => $facts['adSales'],
            self::NetProfit => Facts::contribution($facts),
            self::Acos => Facts::acos($facts),
            self::Tacos => Facts::tacos($facts),
        };
    }

    /** @return list<self> metrics the user may see */
    public static function visibleTo(?User $user): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $m) => $m->requires() === null || ($user && $user->hasPermission($m->requires())),
        ));
    }

    /** @return array<string, mixed> TargetMetricDef */
    public function definition(): array
    {
        $parts = $this->ratioParts();

        return [
            'key' => $this->value,
            'label' => $this->label(),
            'kind' => $this->kind(),
            'aggregation' => $this->isRatio() ? 'ratio' : 'sum',
            'direction' => $this->direction(),
            'numerator' => $parts ? $parts[0]->value : null,
            'denominator' => $parts ? $parts[1]->value : null,
        ];
    }
}
