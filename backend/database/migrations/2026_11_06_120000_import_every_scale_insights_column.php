<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every column of the Scale Insights exports gets a home:
 * - daily_product_metrics can now be filled from the "Product Sales Trend" export (one row per
 *   ASIN and day): which import stored the row, plus the raw columns the fact table lacked;
 * - both daily tables keep the ratios Scale Insights calculates (TACOS, ROI, ACOS, CTR…) exactly
 *   as exported, for reference only: the dashboard recomputes its own from the raw totals.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('daily_product_metrics', function (Blueprint $table) {
            // Null for facts written by integrations; set for imported rows
            $table->foreignId('import_batch_id')->nullable()->after('product_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('import_row_number')->nullable()->after('import_batch_id');
            $table->string('source', 30)->nullable()->after('import_row_number');
            $table->char('currency', 3)->nullable()->after('marketplace');
            $table->unsignedInteger('organic_orders')->nullable()->after('orders');
            $table->unsignedInteger('organic_units')->nullable()->after('organic_orders');
            $table->unsignedInteger('ppc_units')->nullable()->after('ad_orders');
            $table->unsignedInteger('refund_units')->nullable()->after('refunds');
            $table->decimal('promotion_value', 14, 2)->nullable()->after('refund_units');
            $table->unsignedInteger('promotions')->nullable()->after('promotion_value');
            $table->decimal('vat', 14, 2)->nullable()->after('promotions');
            $table->decimal('recoverable_vat_on_fees', 14, 2)->nullable()->after('vat');
            // As exported; Profit is recomputed from the raw columns
            $table->decimal('payout', 14, 2)->nullable()->after('cogs');
            $table->decimal('profits', 14, 2)->nullable()->after('payout');
            $table->json('exported_ratios')->nullable()->after('profits');
        });

        Schema::table('marketplace_daily_metrics', function (Blueprint $table) {
            $table->integer('organic_orders')->nullable()->after('orders');
            $table->integer('organic_units')->nullable()->after('organic_orders');
            $table->json('exported_ratios')->nullable()->after('profits');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_daily_metrics', function (Blueprint $table) {
            $table->dropColumn(['organic_orders', 'organic_units', 'exported_ratios']);
        });
        Schema::table('daily_product_metrics', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_batch_id');
            $table->dropColumn([
                'import_row_number', 'source', 'currency', 'organic_orders', 'organic_units', 'ppc_units', 'refund_units',
                'promotion_value', 'promotions', 'vat', 'recoverable_vat_on_fees', 'payout', 'profits', 'exported_ratios',
            ]);
        });
    }
};
