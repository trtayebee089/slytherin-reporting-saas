<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Forecast (the sheet's "PREDICTION ★") per parent ASIN, period and additive metric of a target
 * plan. The account forecast is the sum of its parents; ratios (TACoS, margin, conversion…)
 * are derived from the additive values, never stored.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_parent_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            // The parent ASIN, or the product's own ASIN when it has no parent
            $table->string('parent_asin', 10);
            $table->unsignedTinyInteger('period_number');
            // sales | units | promo | refunds | amazonFees | cogs | adSpend | sessions
            $table->string('metric', 32);
            // Money in the plan's currency; costs as positive amounts
            $table->decimal('value', 18, 4);
            // manual | demo (sample data that can be cleared)
            $table->string('source', 20)->default('manual');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['target_plan_id', 'parent_asin', 'period_number', 'metric'], 'target_parent_values_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_parent_values');
    }
};
