<?php

namespace App\Services\Targets;

use App\Models\Client;
use App\Models\User;
use App\Services\DataFeeder\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * The client's active parent list (Target Planner › Parent breakdown › Active parents, 1 Dec
 * 2026): when set, the parent breakdown and the forecast editor show only these parent ASINs
 * (a product without variations by its own ASIN), and the breakdown's account block is their
 * total. Empty = every parent counts.
 */
class ActiveParentList
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array<string, string|null> active parent ASIN => typed label (empty: no list) */
    public function activeAsins(Client $client): array
    {
        return DB::table('report_parents')->where('client_id', $client->id)->orderBy('parent_asin')
            ->pluck('title', 'parent_asin')->all();
    }

    /**
     * The parent buckets the list stands for: an entry that is a child in the catalog stands for
     * its parent (the breakdown never shows children; their figures are in the parent's block).
     *
     * @return array<string, true> parent ASIN => true (empty: no list)
     */
    public function parentKeys(Client $client): array
    {
        $asins = array_map('strval', array_keys($this->activeAsins($client)));
        if (! $asins) {
            return [];
        }
        $parentOf = DB::table('products')->where('client_id', $client->id)->whereIn('asin', $asins)
            ->whereNotNull('parent_asin')->where('parent_asin', '!=', '')->pluck('parent_asin', 'asin')->all();

        $out = [];
        foreach ($asins as $a) {
            $out[(string) ($parentOf[$a] ?? $a)] = true;
        }

        return $out;
    }

    /**
     * The list with each parent's real product name: the catalog's parent title (not the
     * "Parent <ASIN>" placeholder), else its first child's title; the typed label (`label`)
     * only when the catalog does not know the ASIN.
     */
    public function parents(Client $client): array
    {
        $catalog = DB::table('products')->where('client_id', $client->id)
            ->whereRaw("title <> CONCAT('Parent ', asin)")->pluck('title', 'asin')->all();
        $childTitles = DB::table('products')->where('client_id', $client->id)->where('is_parent', false)
            ->whereNotNull('parent_asin')->orderByDesc('id')->pluck('title', 'parent_asin')->all();
        $children = DB::table('products')->where('client_id', $client->id)->where('is_parent', false)
            ->whereNotNull('parent_asin')->selectRaw('parent_asin, COUNT(*) AS n')->groupBy('parent_asin')->pluck('n', 'parent_asin')->all();

        $out = [];
        foreach ($this->activeAsins($client) as $asin => $label) {
            $out[] = [
                'asin' => $asin,
                'title' => $catalog[$asin] ?? $childTitles[$asin] ?? $label,
                'label' => $label,
                'children' => (int) ($children[$asin] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Replace the list. Accepts ASINs with optional labels.
     *
     * @param  list<array{asin: string, title?: string|null}>  $items
     */
    public function save(Client $client, array $items, ?User $user): array
    {
        $before = array_keys($this->activeAsins($client));
        $rows = [];
        foreach ($items as $it) {
            $asin = strtoupper(trim($it['asin']));
            $rows[$asin] = ['client_id' => $client->id, 'parent_asin' => $asin,
                'title' => isset($it['title']) && trim((string) $it['title']) !== '' ? mb_substr(trim((string) $it['title']), 0, 500) : null,
                'created_by' => $user?->id, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::transaction(function () use ($client, $rows) {
            DB::table('report_parents')->where('client_id', $client->id)->delete();
            if ($rows) {
                DB::table('report_parents')->insert(array_values($rows));
            }
        });
        $this->audit->log($client->id, $user, 'report_parents.updated', 'client', $client->id,
            ['parents' => $before], ['parents' => array_keys($rows)]);

        return $this->parents($client);
    }
}
