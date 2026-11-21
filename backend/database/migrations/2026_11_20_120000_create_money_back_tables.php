<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money Back: Sellerboard "Money Back › Returns" and "Money Back › Lost & Damaged" reports.
 * Each import upserts claim items (report figures are refreshed, the team's case tracking is kept).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('money_back_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('report_type', 20); // returns | lost_damaged
            $table->string('file_name');
            $table->char('sha256', 64);
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('items_new')->default(0);
            $table->unsignedInteger('items_updated')->default(0);
            $table->unsignedInteger('items_dropped')->default(0);
            $table->unsignedInteger('matched')->default(0);
            $table->unsignedInteger('unmatched')->default(0);
            $table->decimal('report_total', 14, 2)->default(0);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'report_type', 'created_at']);
        });

        Schema::create('money_back_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('report_type', 20);
            // returns: order|asin|refund date; lost_damaged: asin
            $table->string('item_key', 120);
            $table->string('marketplace', 2)->nullable();
            $table->char('currency', 3)->default('USD');

            // Product as exported, and how it was matched to the catalog
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('asin', 10)->nullable();
            $table->string('sku', 80)->nullable();
            $table->string('product_name', 500);
            $table->string('match_method', 10)->default('none'); // asin | sku | title | manual | none

            // Returns report
            $table->string('order_id', 30)->nullable();
            $table->date('refund_date')->nullable();
            $table->date('order_date')->nullable();
            $table->integer('units_sold')->nullable();
            $table->decimal('sale_amount', 14, 2)->nullable();
            $table->integer('units_to_return')->nullable();
            $table->decimal('refunded_amount', 14, 2)->nullable();
            $table->integer('units_received')->nullable();
            $table->integer('days_since_claim')->nullable();
            $table->decimal('reimbursed_cash', 14, 2)->nullable();
            $table->decimal('reimbursed_inventory', 14, 2)->nullable();

            // Lost & Damaged report
            $table->integer('units_lost')->nullable();
            $table->integer('units_damaged')->nullable();
            $table->integer('units_found')->nullable();
            $table->integer('units_reimbursed')->nullable();
            $table->integer('units_missing')->nullable();
            $table->date('last_event_date')->nullable();
            $table->json('events')->nullable();

            // Both
            $table->decimal('estimated_amount', 14, 2)->nullable();
            $table->string('report_status', 80)->nullable();

            // Case tracking (kept across imports)
            $table->string('case_status', 24)->default('new');
            $table->string('case_id', 60)->nullable();
            $table->decimal('reimbursed_amount', 14, 2)->nullable();
            $table->text('comments')->nullable();
            $table->foreignId('case_updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('case_updated_at')->nullable();

            $table->boolean('in_latest_report')->default(true);
            $table->foreignId('first_import_id')->nullable()->constrained('money_back_imports')->nullOnDelete();
            $table->foreignId('last_import_id')->nullable()->constrained('money_back_imports')->nullOnDelete();
            $table->timestamps();

            $table->unique(['client_id', 'report_type', 'item_key']);
            $table->index(['client_id', 'report_type', 'case_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_back_items');
        Schema::dropIfExists('money_back_imports');
    }
};
