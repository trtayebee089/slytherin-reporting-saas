<?php

/*
| Target Planner (monthly targets split into performance periods). See docs/architecture.md ›
| Target Planner for the formulas.
*/
return [
    // Last day of every period except the final one, which always ends on the last day of the
    // month. [10, 20] gives 1–10, 11–20 and 21–end. A plan stores its own boundaries when it is
    // created, so changing this only affects plans created afterwards.
    'period_end_days' => [10, 20],

    /*
    | Status thresholds.
    | - Additive "higher is better" metrics compare the projected final value with the target
    |   (projected achievement): >= ahead → ahead, >= on_track → on track, >= behind → behind,
    |   otherwise at risk. A finished period is achieved at 100 %, behind from `behind`.
    | - Ratios where lower is better (ACOS, TACoS) compare the actual ratio with the target:
    |   <= target × ratio_ahead → ahead, <= target → on track, <= target × ratio_behind → behind.
    | - Budgets (ad spend) are on track while the projection stays within ± budget_on_track of
    |   the target, behind within ± budget_behind, at risk beyond that (over- or under-spending).
    */
    'thresholds' => [
        'ahead' => 1.05,
        'on_track' => 0.95,
        'behind' => 0.70,
        'ratio_ahead' => 0.95,
        'ratio_behind' => 1.10,
        'budget_on_track' => 0.05,
        'budget_behind' => 0.15,
    ],
];
