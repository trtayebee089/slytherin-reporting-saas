<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Shopify store reporting (docs/data-feeder.md › Shopify):
 * - shopify_daily_metrics: Shopify's daily sales report, one row per client, source and day;
 * - shopify_period_costs: Meta Ads results and the Sellerboard-tracked store costs (shipping,
 *   payment fees, COGS, taxes, Google Ads spend, Amazon MCF fees), per period or per day.
 * Contribution profit = total sales − shipping − payment fees − COGS − taxes − Meta spend −
 * Google spend − MCF fees (the agency's bi-weekly report formula).
 */
return new class extends Migration
{
    public function up(): void
    {
        $facts = function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('import_row_number');
            $table->string('source', 30);
            $table->char('currency', 3);
        };

        Schema::create('shopify_daily_metrics', function (Blueprint $table) use ($facts) {
            $facts($table);
            $table->date('date');
            $table->decimal('total_sales', 18, 4);
            $table->unsignedInteger('sessions');
            $table->unsignedInteger('orders');
            $table->unsignedInteger('checkout_sessions')->nullable();
            $table->decimal('gross_sales', 18, 4)->nullable();
            $table->decimal('discounts', 18, 4)->nullable();
            $table->unsignedInteger('cart_sessions')->nullable();
            $table->unsignedInteger('returning_customers')->nullable();
            $table->decimal('gross_profit', 18, 4)->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'source', 'date'], 'sdm_natural_key');
            $table->index(['client_id', 'date']);
        });

        // Imported rows carry their batch; rows typed in on the Data Feeder page (source "manual")
        // carry who saved them instead
        Schema::create('shopify_period_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_batch_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedInteger('import_row_number')->nullable();
            $table->string('source', 30);
            $table->char('currency', 3);
            $table->date('period_start');
            $table->date('period_end');
            // "Shopify Sales" of the period financials (Sellerboard); kept apart from the daily report's total sales
            $table->decimal('shopify_sales', 18, 4)->nullable();
            $table->decimal('meta_ad_sales', 18, 4)->nullable();
            $table->unsignedInteger('meta_ad_orders')->nullable();
            $table->decimal('meta_ad_spend', 18, 4)->nullable();
            $table->unsignedInteger('meta_clicks')->nullable();
            $table->unsignedBigInteger('meta_impressions')->nullable();
            $table->decimal('google_ad_spend', 18, 4)->nullable();
            $table->decimal('shipping_costs', 18, 4)->nullable();
            $table->decimal('payment_fees', 18, 4)->nullable();
            $table->decimal('cost_of_goods', 18, 4)->nullable();
            $table->decimal('taxes', 18, 4)->nullable();
            $table->decimal('mcf_fees', 18, 4)->nullable();
            $table->string('notes', 500)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'source', 'period_start', 'period_end'], 'spc_natural_key');
            $table->index(['client_id', 'period_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopify_period_costs');
        Schema::dropIfExists('shopify_daily_metrics');
    }
};
