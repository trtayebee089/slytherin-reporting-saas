<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Amazon Ads structure: campaigns → ad groups → targets → search terms, with daily metrics at
 * the target and search-term level. Campaign and ad-group figures are roll-ups of targets.
 * external_id is the Amazon Ads id so report re-imports upsert instead of duplicating.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->string('external_id', 64);
            $table->string('name');
            $table->string('type', 2);        // SP | SB | SD
            $table->string('status', 10);     // enabled | paused | archived
            $table->string('targeting', 6);   // manual | auto
            $table->decimal('daily_budget', 12, 2);
            $table->timestamps();
            $table->unique(['client_id', 'external_id']);
            $table->index(['client_id', 'marketplace']);
        });

        Schema::create('ad_campaign_products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unique(['ad_campaign_id', 'product_id']);
        });

        Schema::create('ad_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('name');
            $table->string('status', 10);
            $table->decimal('default_bid', 10, 2);
            $table->timestamps();
            $table->unique(['ad_campaign_id', 'external_id']);
        });

        Schema::create('ad_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_group_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->string('text');
            $table->string('match_type', 10); // exact | phrase | broad | asin | category | audience
            $table->string('status', 10);
            $table->decimal('bid', 10, 2);
            $table->timestamps();
            $table->unique(['ad_group_id', 'external_id']);
            $table->index('ad_campaign_id');
        });

        Schema::create('ad_search_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ad_target_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $table->string('text');
            $table->timestamps();
            $table->unique(['ad_target_id', 'text']);
            $table->index('ad_campaign_id');
        });

        $metrics = function (Blueprint $table) {
            $table->date('date');
            $table->unsignedBigInteger('impressions')->default(0);
            $table->unsignedInteger('clicks')->default(0);
            $table->decimal('spend', 12, 2)->default(0);
            $table->decimal('sales', 12, 2)->default(0);
            $table->unsignedInteger('orders')->default(0);
            $table->timestamps();
        };

        Schema::create('ad_target_daily_metrics', function (Blueprint $table) use ($metrics) {
            $table->id();
            $table->foreignId('ad_target_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $metrics($table);
            $table->unique(['ad_target_id', 'date']);
            $table->index(['ad_campaign_id', 'date']);
        });

        Schema::create('ad_search_term_daily_metrics', function (Blueprint $table) use ($metrics) {
            $table->id();
            $table->foreignId('ad_search_term_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ad_campaign_id')->constrained()->cascadeOnDelete();
            $metrics($table);
            $table->unique(['ad_search_term_id', 'date'], 'astdm_term_date_unique');
            $table->index(['ad_campaign_id', 'date'], 'astdm_campaign_date_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ad_search_term_daily_metrics');
        Schema::dropIfExists('ad_target_daily_metrics');
        Schema::dropIfExists('ad_search_terms');
        Schema::dropIfExists('ad_targets');
        Schema::dropIfExists('ad_groups');
        Schema::dropIfExists('ad_campaign_products');
        Schema::dropIfExists('ad_campaigns');
    }
};
