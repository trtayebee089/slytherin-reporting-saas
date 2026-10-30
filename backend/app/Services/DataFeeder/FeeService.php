<?php

namespace App\Services\DataFeeder;

use App\Models\AmazonFeeEntry;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Manually recorded Amazon fees (for charges an export does not include).
 * - Every change is a new version; the previous version is kept with status "superseded".
 * - Voiding keeps the entry and records why.
 * - An identical active entry (market, category, period, amount, currency, reference) triggers a
 *   duplicate warning (409) unless the user confirms it is a separate charge: equal amounts are
 *   legitimate (the same monthly fee, two identical shipments), so nothing is auto-discarded.
 */
class FeeService
{
    public function __construct(private readonly AuditLogger $audit) {}

    /** @return list<AmazonFeeEntry> */
    public function duplicates(Client $client, array $d, ?int $ignoreRootId = null): array
    {
        return AmazonFeeEntry::query()
            ->where('client_id', $client->id)->where('status', 'active')
            ->where('market', $d['market'])->where('category', $d['category'])
            ->where('period_start', $d['periodStart'])->where('period_end', $d['periodEnd'])
            ->where('currency', $d['currency'])->where('amount', $d['amount'])
            ->where(fn ($q) => ($d['reference'] ?? null) === null ? $q->whereNull('reference') : $q->where('reference', $d['reference']))
            ->when($ignoreRootId, fn ($q) => $q->where('root_id', '!=', $ignoreRootId))
            ->get()->all();
    }

    private function guardDuplicates(Client $client, array $d, ?int $ignoreRootId = null): void
    {
        if (! empty($d['confirmDuplicate'])) {
            return;
        }
        $dupes = $this->duplicates($client, $d, $ignoreRootId);
        if ($dupes) {
            throw new HttpException(409, 'An identical fee is already recorded (entry #'.implode(', #', array_map(fn ($e) => $e->root_id, $dupes)).'). Confirm if this is a separate charge.');
        }
    }

    private function attributes(array $d): array
    {
        return [
            'market' => $d['market'],
            'category' => $d['category'],
            'period_start' => $d['periodStart'],
            'period_end' => $d['periodEnd'],
            'amount' => $d['amount'],
            'currency' => $d['currency'],
            'reference_type' => $d['referenceType'] ?? null,
            'reference' => $d['reference'] ?? null,
            'notes' => $d['notes'] ?? null,
            'source_description' => $d['sourceDescription'] ?? null,
        ];
    }

    public function create(Client $client, User $user, array $d): AmazonFeeEntry
    {
        $this->guardDuplicates($client, $d);

        return DB::transaction(function () use ($client, $user, $d) {
            $entry = AmazonFeeEntry::create($this->attributes($d) + ['client_id' => $client->id, 'status' => 'active', 'version' => 1, 'created_by' => $user->id]);
            $entry->forceFill(['root_id' => $entry->id])->save();
            $this->audit->log($client->id, $user, 'fee.created', 'fee', $entry->id, null, self::snapshot($entry));

            return $entry;
        });
    }

    /** Correction: a new version replaces the current one, which is kept as "superseded" */
    public function correct(Client $client, User $user, AmazonFeeEntry $current, array $d): AmazonFeeEntry
    {
        if ($current->status !== 'active') {
            throw new HttpException(409, 'Only the current version of an active fee can be corrected.');
        }
        $this->guardDuplicates($client, $d, $current->root_id);

        return DB::transaction(function () use ($client, $user, $current, $d) {
            $locked = AmazonFeeEntry::query()->whereKey($current->id)->lockForUpdate()->first();
            if ($locked->status !== 'active') {
                throw new HttpException(409, 'This fee was changed by someone else. Reload and try again.');
            }
            $locked->forceFill(['status' => 'superseded'])->save();
            $next = AmazonFeeEntry::create($this->attributes($d) + [
                'client_id' => $client->id, 'status' => 'active', 'version' => $locked->version + 1, 'root_id' => $locked->root_id,
                'supersedes_id' => $locked->id, 'change_reason' => $d['reason'], 'created_by' => $user->id,
            ]);
            $this->audit->log($client->id, $user, 'fee.corrected', 'fee', $locked->root_id, self::snapshot($locked), self::snapshot($next), ['reason' => $d['reason']]);

            return $next;
        });
    }

    public function void(Client $client, User $user, AmazonFeeEntry $current, string $reason): AmazonFeeEntry
    {
        if ($current->status !== 'active') {
            throw new HttpException(409, 'Only an active fee can be voided.');
        }
        $current->forceFill(['status' => 'void', 'change_reason' => $reason])->save();
        $this->audit->log($client->id, $user, 'fee.voided', 'fee', $current->root_id, self::snapshot($current), null, ['reason' => $reason]);

        return $current;
    }

    public static function snapshot(AmazonFeeEntry $e): array
    {
        return [
            'version' => $e->version,
            'market' => $e->market,
            'category' => $e->category,
            'periodStart' => $e->period_start->toDateString(),
            'periodEnd' => $e->period_end->toDateString(),
            'amount' => (float) $e->amount,
            'currency' => $e->currency,
            'reference' => $e->reference,
            'status' => $e->status,
        ];
    }

    /** AmazonFeeEntry (API) */
    public static function entry(AmazonFeeEntry $e): array
    {
        $cat = config("data_feeder.fee_categories.{$e->category}");

        return [
            'id' => (string) $e->id,
            'entryId' => (string) $e->root_id,
            'version' => $e->version,
            'status' => $e->status,
            'market' => $e->market,
            'category' => $e->category,
            'categoryLabel' => $cat['label'] ?? $e->category,
            'periodStart' => $e->period_start->toDateString(),
            'periodEnd' => $e->period_end->toDateString(),
            'amount' => (float) $e->amount,
            'currency' => $e->currency,
            'referenceType' => $e->reference_type,
            'reference' => $e->reference,
            'notes' => $e->notes,
            'sourceDescription' => $e->source_description,
            'changeReason' => $e->change_reason,
            'createdBy' => $e->creator?->name ?: ($e->creator?->email ?? 'Unknown'),
            'createdAt' => $e->created_at->toIso8601ZuluString(),
            'updatedAt' => $e->updated_at->toIso8601ZuluString(),
            // Category already present in the per-ASIN facts (referral, FBA, storage): kept for reconciliation only
            'coveredByAsinFacts' => ($cat['fact_column'] ?? null) !== null,
        ];
    }
}
