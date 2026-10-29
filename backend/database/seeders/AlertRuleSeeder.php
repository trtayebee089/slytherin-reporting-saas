<?php

namespace Database\Seeders;

use App\Models\AlertRule;
use Illuminate\Database\Seeder;

/** Default alert rules (the same set the mock ships). Existing rules are left untouched. */
class AlertRuleSeeder extends Seeder
{
    public const RULES = [
        ['public_id' => 'rule_tacos', 'name' => 'TACoS above ceiling', 'metric' => 'tacos', 'condition' => 'above', 'threshold' => 0.165, 'marketplace' => 'ALL', 'channel' => 'slack', 'severity' => 'high', 'enabled' => true],
        ['public_id' => 'rule_cover', 'name' => 'Stock cover under 14 days', 'metric' => 'days_of_cover', 'condition' => 'below', 'threshold' => 14, 'marketplace' => 'ALL', 'channel' => 'clickup', 'severity' => 'high', 'enabled' => true],
        ['public_id' => 'rule_sales_drop', 'name' => 'Sales drop week over week', 'metric' => 'sales_change', 'condition' => 'drops_by', 'threshold' => 0.07, 'marketplace' => 'ALL', 'channel' => 'slack', 'severity' => 'medium', 'enabled' => true],
        ['public_id' => 'rule_buybox', 'name' => 'Buy Box under 90%', 'metric' => 'buy_box_pct', 'condition' => 'below', 'threshold' => 0.9, 'marketplace' => 'ALL', 'channel' => 'email', 'severity' => 'high', 'enabled' => true],
        ['public_id' => 'rule_rating', 'name' => 'Rating under 4.2★', 'metric' => 'rating', 'condition' => 'below', 'threshold' => 4.2, 'marketplace' => 'ALL', 'channel' => 'email', 'severity' => 'medium', 'enabled' => true],
        ['public_id' => 'rule_waste', 'name' => 'Spend with no sales (14 days)', 'metric' => 'spend_no_sales', 'condition' => 'above', 'threshold' => 50, 'marketplace' => 'ALL', 'channel' => 'clickup', 'severity' => 'medium', 'enabled' => true],
        ['public_id' => 'rule_acos_ca', 'name' => 'CA ACoS above 40%', 'metric' => 'acos', 'condition' => 'above', 'threshold' => 0.4, 'marketplace' => 'CA', 'channel' => 'slack', 'severity' => 'medium', 'enabled' => false],
    ];

    public function run(): void
    {
        foreach (self::RULES as $rule) {
            AlertRule::query()->firstOrCreate(['public_id' => $rule['public_id']], $rule);
        }
    }
}
