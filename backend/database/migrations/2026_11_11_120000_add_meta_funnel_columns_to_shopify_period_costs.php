<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta Ads Manager export columns the Shopify report now shows: "Adds to cart" and
 * "Content views" (docs/data-feeder.md › Meta Ads).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shopify_period_costs', function (Blueprint $table) {
            $table->unsignedInteger('meta_adds_to_cart')->nullable()->after('meta_impressions');
            $table->unsignedInteger('meta_content_views')->nullable()->after('meta_adds_to_cart');
        });
    }

    public function down(): void
    {
        Schema::table('shopify_period_costs', function (Blueprint $table) {
            $table->dropColumn(['meta_adds_to_cart', 'meta_content_views']);
        });
    }
};
