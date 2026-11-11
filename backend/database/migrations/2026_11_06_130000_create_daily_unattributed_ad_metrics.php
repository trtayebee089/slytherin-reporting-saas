<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rows of a per-product export that belong to no ASIN, e.g. Scale Insights' daily
 * "Sponsored Brands Product Collection/Brand Video" line (ASIN "NA"): real ad spend and ad sales
 * that cannot be attributed to a product. Same columns as daily_product_metrics, keyed by name.
 * Reports add them to marketplace-level ad totals built from product rows (never to a product).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_unattributed_ad_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('import_row_number');
            $table->string('source', 30);
            $table->string('marketplace', 2);
            $table->char('currency', 3);
            $table->date('date');
            $table->string('name', 255);
            $table->decimal('sales', 14, 2)->default(0);
            $table->unsignedInteger('units')->default(0);
            $table->unsignedInteger('orders')->default(0);
            $table->unsignedInteger('organic_orders')->nullable();
            $table->unsignedInteger('organic_units')->nullable();
            $table->unsignedInteger('sessions')->default(0);
            $table->unsignedInteger('refund_units')->nullable();
            $table->decimal('refunds', 14, 2)->default(0);
            $table->decimal('promotion_value', 14, 2)->nullable();
            $table->unsignedInteger('promotions')->nullable();
            $table->decimal('vat', 14, 2)->nullable();
            $table->decimal('recoverable_vat_on_fees', 14, 2)->nullable();
            $table->decimal('referral_fees', 14, 2)->default(0);
            $table->decimal('fba_fees', 14, 2)->default(0);
            $table->decimal('cogs', 14, 2)->default(0);
            $table->decimal('ad_spend', 14, 2)->default(0);
            $table->decimal('ad_sales', 14, 2)->default(0);
            $table->unsignedInteger('ad_orders')->default(0);
            $table->unsignedInteger('ppc_units')->nullable();
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->decimal('payout', 14, 2)->nullable();
            $table->decimal('profits', 14, 2)->nullable();
            $table->json('exported_ratios')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'marketplace', 'name', 'date'], 'duam_natural_key');
            $table->index(['client_id', 'marketplace', 'date'], 'duam_client_mp_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_unattributed_ad_metrics');
    }
};
