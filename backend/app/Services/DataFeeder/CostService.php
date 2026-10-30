<?php

namespace App\Services\DataFeeder;

use App\Enums\Marketplace;
use App\Models\Client;
use App\Models\ImportBatch;
use App\Models\Product;
use App\Models\ProductCost;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Effective-dated product unit costs (COGS).
 *
 * Policy (docs/data-feeder.md):
 * - a cost applies from its effective date until the next effective date for the same product
 *   and marketplace scope; earlier report periods keep their earlier cost;
 * - a marketplace-specific cost (in that marketplace's currency) wins over the product's default
 *   cost (marketplace blank, entered in USD and converted with the configured fixed rate);
 * - correcting a cost with the same effective date supersedes the old row, which stays in history;
 * - products without any applicable cost are "unconfigured": Profit falls back to the COGS reported
 *   by the data source (0 when none) and lists those ASINs in cogsCoverage.
 */
class CostService
{
    public function __construct(private readonly AuditLogger $audit) {}

    public static function requiredCurrency(?string $marketplace): string
    {
        return $marketplace ? Marketplace::from($marketplace)->currency() : 'USD';
    }

    public function activeFor(Product $product, ?string $marketplace, string $effectiveFrom): ?ProductCost
    {
        return ProductCost::query()->where('active_key', ProductCost::activeKey($product->id, $marketplace, $effectiveFrom))->first();
    }

    /**
     * Create a cost version. When an active version exists for the same product, marketplace and
     * effective date this is a correction: it needs a reason and supersedes that version.
     *
     * @param  array{marketplace: ?string, unitCost: string|float, currency: string, effectiveFrom: string, supplierCost?: string|float|null, notes?: ?string, reference?: ?string, reason?: ?string}  $data
     */
    public function save(Client $client, Product $product, array $data, ?User $user, string $source = 'manual', ?ImportBatch $batch = null): ProductCost
    {
        $marketplace = $data['marketplace'] ?? null;
        $currency = strtoupper($data['currency']);
        if ($currency !== self::requiredCurrency($marketplace)) {
            throw ValidationException::withMessages(['currency' => $marketplace
                ? "Costs for $marketplace must be entered in ".self::requiredCurrency($marketplace).'.'
                : 'Default costs (all marketplaces) must be entered in USD.']);
        }
        if ($marketplace && ! in_array($marketplace, $client->marketplaceCodes(), true)) {
            throw ValidationException::withMessages(['marketplace' => "This client does not sell in $marketplace."]);
        }

        return DB::transaction(function () use ($client, $product, $data, $user, $source, $batch, $marketplace, $currency) {
            $key = ProductCost::activeKey($product->id, $marketplace, $data['effectiveFrom']);
            $previous = ProductCost::query()->where('active_key', $key)->lockForUpdate()->first();
            if ($previous && empty($data['reason'])) {
                throw ValidationException::withMessages(['reason' => 'A cost already starts on this date. Give a reason to correct it.']);
            }

            $cost = new ProductCost([
                'client_id' => $client->id,
                'product_id' => $product->id,
                'marketplace' => $marketplace,
                'currency' => $currency,
                'unit_cost' => $data['unitCost'],
                'supplier_cost' => $data['supplierCost'] ?? null,
                'effective_from' => $data['effectiveFrom'],
                'notes' => $data['notes'] ?? null,
                'reference' => $data['reference'] ?? null,
                'source' => $source,
                'import_batch_id' => $batch?->id,
                'created_by' => $user?->id,
                'change_reason' => $data['reason'] ?? null,
            ]);

            if ($previous) {
                $previous->forceFill(['active_key' => null, 'superseded_at' => now()])->save();
            }
            $cost->active_key = $key;
            $cost->save();
            if ($previous) {
                $previous->forceFill(['superseded_by_id' => $cost->id])->save();
            }

            $this->audit->log(
                $client->id,
                $user,
                $previous ? 'cogs.corrected' : 'cogs.created',
                'product',
                $product->id,
                $previous ? self::snapshot($previous) : null,
                self::snapshot($cost),
                array_filter(['source' => $source, 'importBatchId' => $batch?->id, 'reason' => $data['reason'] ?? null]),
            );

            return $cost;
        });
    }

    public static function snapshot(ProductCost $c): array
    {
        return [
            'id' => (string) $c->id,
            'marketplace' => $c->marketplace,
            'unitCost' => (float) $c->unit_cost,
            'currency' => $c->currency,
            'effectiveFrom' => $c->effective_from->toDateString(),
            'supplierCost' => $c->supplier_cost !== null ? (float) $c->supplier_cost : null,
        ];
    }

    /** ProductCostEntry */
    public static function entry(ProductCost $c): array
    {
        return self::snapshot($c) + [
            'notes' => $c->notes,
            'reference' => $c->reference,
            'source' => $c->source,
            'importBatchId' => $c->import_batch_id ? (string) $c->import_batch_id : null,
            'createdBy' => $c->creator?->name ?: ($c->creator?->email ?? 'System'),
            'createdAt' => $c->created_at->toIso8601ZuluString(),
            'supersededAt' => $c->superseded_at?->toIso8601ZuluString(),
            'changeReason' => $c->change_reason,
            'active' => $c->superseded_at === null,
        ];
    }
}
