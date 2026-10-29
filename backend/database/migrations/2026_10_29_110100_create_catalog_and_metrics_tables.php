<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog (parent/child ASINs per client) and the daily fact table every analytics endpoint
 * aggregates. Money is stored in the marketplace's local currency with 2 decimals; USD
 * roll-ups multiply by marketplaces.usd_rate at query time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('asin', 10);
            // Parent ASINs are rows too (is_parent = true); children point at them by ASIN
            $table->string('parent_asin', 10)->nullable();
            $table->boolean('is_parent')->default(false);
            $table->string('title', 500);
            $table->string('short_title')->nullable();
            $table->string('sku', 80)->nullable();
            $table->string('brand')->nullable();
            $table->string('category', 60)->default('other');
            $table->string('bsr_category')->nullable();
            $table->string('image_url', 500)->nullable();
            $table->date('launch_date')->nullable();
            $table->decimal('rating', 3, 2)->nullable();
            $table->unsignedInteger('review_count')->default(0);
            $table->decimal('cubic_feet', 8, 4)->nullable();
            // Listing content health (from the catalog / listings API)
            $table->unsignedTinyInteger('bullet_count')->default(0);
            $table->unsignedTinyInteger('image_count')->default(0);
            $table->boolean('has_aplus')->default(false);
            $table->timestamps();
            $table->unique(['client_id', 'asin']);
            $table->index(['client_id', 'parent_asin']);
            $table->index(['client_id', 'launch_date']);
        });

        Schema::create('product_marketplaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->foreign('marketplace')->references('code')->on('marketplaces');
            $table->decimal('price', 12, 2);
            $table->unsignedInteger('bsr')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['product_id', 'marketplace']);
        });

        Schema::create('daily_product_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->date('date');
            $table->unsignedInteger('units')->default(0);
            $table->unsignedInteger('orders')->default(0);
            $table->unsignedInteger('sessions')->default(0);
            // Share of sessions with the Buy Box (0–1); weighted by sessions when aggregated
            $table->decimal('buy_box_pct', 6, 4)->default(0);
            $table->decimal('sales', 14, 2)->default(0);
            $table->decimal('ad_spend', 14, 2)->default(0);
            $table->decimal('ad_sales', 14, 2)->default(0);
            $table->unsignedInteger('ad_orders')->default(0);
            $table->unsignedBigInteger('clicks')->default(0);
            $table->unsignedBigInteger('impressions')->default(0);
            $table->decimal('sp_spend', 14, 2)->default(0);
            $table->decimal('sb_spend', 14, 2)->default(0);
            $table->decimal('sd_spend', 14, 2)->default(0);
            $table->decimal('sp_sales', 14, 2)->default(0);
            $table->decimal('sb_sales', 14, 2)->default(0);
            $table->decimal('sd_sales', 14, 2)->default(0);
            $table->decimal('referral_fees', 14, 2)->default(0);
            $table->decimal('fba_fees', 14, 2)->default(0);
            $table->decimal('storage_fees', 14, 2)->default(0);
            $table->decimal('refunds', 14, 2)->default(0);
            $table->decimal('cogs', 14, 2)->default(0);
            $table->timestamps();
            // Idempotent ingestion: integrations upsert on this key
            $table->unique(['product_id', 'marketplace', 'date'], 'dpm_product_mp_date_unique');
            $table->index(['client_id', 'marketplace', 'date'], 'dpm_client_mp_date_index');
            $table->index(['client_id', 'date']);
        });

        Schema::create('product_review_stats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('month'); // first day of the month
            $table->decimal('rating', 3, 2);
            $table->unsignedInteger('reviews');
            $table->unsignedInteger('new_reviews');
            $table->timestamps();
            $table->unique(['product_id', 'month']);
        });

        Schema::create('listing_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('severity', 10);
            $table->string('title');
            $table->text('detail');
            $table->date('detected_on');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['product_id', 'resolved_at']);
        });

        Schema::create('product_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->text('body');
            $table->timestamps();
            $table->index(['product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_notes');
        Schema::dropIfExists('listing_issues');
        Schema::dropIfExists('product_review_stats');
        Schema::dropIfExists('daily_product_metrics');
        Schema::dropIfExists('product_marketplaces');
        Schema::dropIfExists('products');
    }
};
