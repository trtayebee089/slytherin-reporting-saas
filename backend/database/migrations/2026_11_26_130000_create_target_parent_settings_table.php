<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a parent's forecast is made (the sheet's growth factors): a base (same period last year,
 * the previous days, or a monthly amount typed in) and growth for sales-driven metrics and for
 * PPC spend. Saving a setting recomputes that parent's target_parent_values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_parent_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            $table->string('parent_asin', 10);
            // ly | previous | manual
            $table->string('base', 10);
            // Fractions: 0.15 = +15 %
            $table->decimal('sales_growth', 8, 4)->default(0);
            $table->decimal('ad_growth', 8, 4)->default(0);
            // base = manual: monthly amounts in the plan's currency
            $table->decimal('manual_sales', 18, 2)->nullable();
            $table->decimal('manual_ad_spend', 18, 2)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['target_plan_id', 'parent_asin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_parent_settings');
    }
};
