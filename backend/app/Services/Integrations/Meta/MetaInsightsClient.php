<?php

namespace App\Services\Integrations\Meta;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin wrapper over the Meta Marketing API (Graph API) calls the sync needs:
 * an ad account's details and its account-level daily insights.
 */
class MetaInsightsClient
{
    /** Ads Manager's "Purchases" and friends, in the order Meta prefers them */
    private const PURCHASE = ['omni_purchase', 'purchase', 'offsite_conversion.fb_pixel_purchase'];

    private const ADD_TO_CART = ['omni_add_to_cart', 'add_to_cart', 'offsite_conversion.fb_pixel_add_to_cart'];

    private const VIEW_CONTENT = ['omni_view_content', 'view_content', 'offsite_conversion.fb_pixel_view_content'];

    public function configured(): bool
    {
        return (string) config('services.meta.token') !== '';
    }

    /** "act_123" whatever form the ID was given in ("123", "act_123") */
    public static function normalizeAccountId(string $id): string
    {
        $id = trim($id);
        if (! preg_match('/^(act_)?(\d{5,20})$/', $id, $m)) {
            throw new RuntimeException("\"$id\" is not a Meta ad account ID (expected act_<digits>).");
        }

        return 'act_'.$m[2];
    }

    /** @return array{id: string, name: string, currency: string, timezone: string} */
    public function account(string $accountId): array
    {
        $r = $this->get($accountId, ['fields' => 'name,currency,timezone_name,account_status']);

        return ['id' => $accountId, 'name' => (string) ($r['name'] ?? $accountId), 'currency' => (string) ($r['currency'] ?? ''),
            'timezone' => (string) ($r['timezone_name'] ?? '')];
    }

    /**
     * Account-level figures per day of [since, until] (days in the ad account's time zone).
     * Days without delivery are absent from Meta's answer. Attribution follows each ad set's own
     * setting, as Ads Manager does by default, so the figures match what the team sees there.
     *
     * @return array<string, array{spend: float, impressions: int, clicks: int, purchases: int, purchase_value: float, adds_to_cart: int, content_views: int}>
     */
    public function dailyInsights(string $accountId, string $since, string $until): array
    {
        $out = [];
        $params = [
            'level' => 'account',
            'time_increment' => 1,
            'time_range' => json_encode(['since' => $since, 'until' => $until]),
            'fields' => 'date_start,spend,impressions,clicks,actions,action_values',
            'use_unified_attribution_setting' => 'true',
            'limit' => 100,
        ];
        $page = $this->get("$accountId/insights", $params);
        while (true) {
            foreach ($page['data'] ?? [] as $row) {
                $out[(string) $row['date_start']] = [
                    'spend' => (float) ($row['spend'] ?? 0),
                    'impressions' => (int) ($row['impressions'] ?? 0),
                    'clicks' => (int) ($row['clicks'] ?? 0),
                    'purchases' => (int) round(self::action($row['actions'] ?? [], self::PURCHASE)),
                    'purchase_value' => self::action($row['action_values'] ?? [], self::PURCHASE),
                    'adds_to_cart' => (int) round(self::action($row['actions'] ?? [], self::ADD_TO_CART)),
                    'content_views' => (int) round(self::action($row['actions'] ?? [], self::VIEW_CONTENT)),
                ];
            }
            $next = $page['paging']['next'] ?? null;
            if (! $next) {
                break;
            }
            $page = $this->send(fn (PendingRequest $h) => $h->get($next));
        }

        return $out;
    }

    /** The first of the given action types that Meta reported (they overlap, so never add them up) */
    private static function action(array $actions, array $types): float
    {
        $byType = [];
        foreach ($actions as $a) {
            $byType[$a['action_type'] ?? ''] = (float) ($a['value'] ?? 0);
        }
        foreach ($types as $t) {
            if (isset($byType[$t])) {
                return $byType[$t];
            }
        }

        return 0.0;
    }

    private function get(string $path, array $query): array
    {
        $url = rtrim((string) config('services.meta.base_url'), '/').'/'.config('services.meta.graph_version').'/'.ltrim($path, '/');

        return $this->send(fn (PendingRequest $h) => $h->get($url, $query));
    }

    private function send(callable $call): array
    {
        if (! $this->configured()) {
            throw new RuntimeException('META_ACCESS_TOKEN is not set.');
        }
        $http = Http::withToken((string) config('services.meta.token'))
            ->acceptJson()
            ->timeout((int) config('services.meta.timeout', 60))
            // Retry rate limits and Meta's transient 5xx answers, not bad requests or auth errors
            ->retry(3, 2000, fn ($e) => $e instanceof RequestException && ($e->response->serverError() || $e->response->status() === 429), throw: false);

        $res = $call($http);
        if ($res->failed()) {
            $err = $res->json('error') ?? [];
            $msg = $err['message'] ?? 'HTTP '.$res->status();
            $code = isset($err['code']) ? " (code {$err['code']})" : '';
            throw new RuntimeException("Meta API: $msg$code");
        }

        return $res->json() ?? [];
    }
}
