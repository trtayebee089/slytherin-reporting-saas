<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * 10-day performance report (Overview › Period report), added 1 Dec 2026:
 * - sellerboard_parent_imports / sellerboard_parent_metrics: the Sellerboard Dashboard export
 *   "Products, group by parent" for one marketplace and period, one row per parent ASIN (a
 *   product without variations is its own parent). Costs are stored as amounts spent (positive).
 * - report_parents: the client's active parent list; the report only counts these parents.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sellerboard_parent_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 3);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('file_name', 255);
            $table->char('file_hash', 64);
            $table->unsignedInteger('rows_total');
            $table->unsignedInteger('parents');
            $table->decimal('sales_total', 18, 4);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'created_at']);
        });

        Schema::create('sellerboard_parent_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_id')->constrained('sellerboard_parent_imports')->cascadeOnDelete();
            $table->string('marketplace', 3);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('parent_asin', 10);
            $table->string('title', 500)->nullable();
            // true: a product without variations (a SKU row with no parent row above it)
            $table->boolean('standalone')->default(false);
            $table->integer('units')->default(0);
            $table->integer('refund_units')->default(0);
            $table->decimal('sales', 18, 4)->default(0);
            $table->decimal('promo', 18, 4)->default(0);
            $table->decimal('ad_spend', 18, 4)->default(0);
            $table->decimal('sp_spend', 18, 4)->default(0);
            $table->decimal('sd_spend', 18, 4)->default(0);
            $table->decimal('sb_spend', 18, 4)->default(0);
            $table->decimal('sbv_spend', 18, 4)->default(0);
            $table->decimal('refund_cost', 18, 4)->default(0);
            $table->decimal('amazon_fees', 18, 4)->default(0);
            $table->decimal('cogs', 18, 4)->default(0);
            $table->decimal('gross_profit', 18, 4)->nullable();
            $table->decimal('net_profit', 18, 4)->nullable();
            $table->unsignedInteger('sessions')->default(0);
            $table->timestamps();
            $table->unique(['client_id', 'marketplace', 'period_start', 'period_end', 'parent_asin'], 'sb_parent_metrics_key');
        });

        Schema::create('report_parents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('parent_asin', 10);
            $table->string('title', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'parent_asin']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_parents');
        Schema::dropIfExists('sellerboard_parent_metrics');
        Schema::dropIfExists('sellerboard_parent_imports');
    }
};
