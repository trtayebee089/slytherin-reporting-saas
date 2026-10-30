<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data Feeder: import batches with row-level outcomes, canonical facts from exported files,
 * effective-dated product costs, versioned manual Amazon fees and an audit trail.
 * Every table is scoped by client_id. Existing tables are reused where they mean the same thing
 * (products for COGS targets, daily_product_metrics stays the per-ASIN fact table).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('import_type', 40);  // config data_feeder.types
            $table->string('source', 30);       // config data_feeder.sources
            // uploaded | preview_ready | committed | failed
            $table->string('status', 20)->default('uploaded')->index();
            $table->string('original_filename');          // sanitized, display only
            $table->string('stored_path', 300)->nullable(); // private disk path; null once purged
            $table->char('file_hash', 64);                 // sha256 of the bytes
            $table->unsignedBigInteger('file_size');
            $table->string('file_format', 5);              // csv | xlsx
            $table->json('sheets')->nullable();
            $table->string('sheet_name')->nullable();
            $table->unsignedInteger('header_row')->nullable();
            $table->json('columns')->nullable();           // detected header names
            $table->json('mapping')->nullable();           // canonical field => column index
            $table->json('sample_rows')->nullable();       // first rows after the header, as displayed
            $table->string('date_format', 6)->default('auto'); // auto | m/d/Y | d/m/Y
            $table->unsignedInteger('mapping_version')->default(0);
            $table->string('market', 2)->nullable();
            $table->char('currency', 3)->nullable();
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            // Fingerprint of file + mapping + options at preview time; confirm refuses stale previews
            $table->char('preview_hash', 64)->nullable();
            $table->unsignedInteger('rows_total')->default(0);
            $table->unsignedInteger('rows_valid')->default(0);
            $table->unsignedInteger('rows_rejected')->default(0);
            $table->unsignedInteger('rows_identical')->default(0);
            $table->unsignedInteger('rows_conflict')->default(0);
            $table->unsignedInteger('rows_imported')->default(0);
            $table->text('error_summary')->nullable();
            $table->timestamp('previewed_at')->nullable();
            $table->timestamp('committed_at')->nullable();
            $table->foreignId('committed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'import_type', 'file_hash']);
            $table->index(['client_id', 'created_at']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('row_number');  // 1-based row in the sheet
            // valid | invalid | duplicate | identical | conflict | imported
            $table->string('status', 12);
            $table->string('natural_key', 190)->nullable();
            $table->json('values')->nullable();      // canonical parsed values
            $table->json('source_values')->nullable(); // mapped source cells as read (provenance)
            $table->json('errors')->nullable();
            $table->json('warnings')->nullable();
            $table->index(['import_batch_id', 'status']);
            $table->index(['import_batch_id', 'row_number']);
        });

        $facts = function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('import_row_number');
            $table->string('source', 30);
            $table->string('market', 2);
            $table->char('currency', 3);
        };

        Schema::create('marketplace_daily_metrics', function (Blueprint $table) use ($facts) {
            $facts($table);
            $table->date('date');
            $table->decimal('sales', 18, 4);
            $table->integer('units');
            $table->decimal('ppc_cost', 18, 4);
            $table->decimal('ppc_sales', 18, 4);
            $table->integer('ppc_orders');
            $table->integer('ppc_units');
            $table->bigInteger('ppc_impressions');
            $table->integer('ppc_clicks');
            $table->integer('orders')->nullable();
            $table->integer('sessions')->nullable();
            $table->integer('refund_units')->nullable();
            $table->decimal('refund_cost', 18, 4)->nullable();
            $table->decimal('promotion_value', 18, 4)->nullable();
            $table->decimal('referral_fees', 18, 4)->nullable();
            $table->decimal('fulfillment_fees', 18, 4)->nullable();
            $table->decimal('cost_of_goods', 18, 4)->nullable();
            $table->decimal('profits', 18, 4)->nullable();
            $table->timestamps();
            // One fact per client, source, market and day: replays are identical, changes conflict
            $table->unique(['client_id', 'source', 'market', 'date'], 'mdm_natural_key');
        });

        Schema::create('marketplace_period_metrics', function (Blueprint $table) use ($facts) {
            $facts($table);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('sales', 18, 4);
            $table->integer('units');
            $table->decimal('advertising_cost', 18, 4);
            $table->decimal('net_profit', 18, 4);
            $table->integer('orders')->nullable();
            $table->decimal('refunds', 18, 4)->nullable();
            $table->decimal('amazon_fees', 18, 4)->nullable();
            $table->decimal('cost_of_goods', 18, 4)->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'source', 'market', 'period_start', 'period_end'], 'mpm_natural_key');
        });

        Schema::create('product_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2)->nullable(); // null = default for every marketplace (USD)
            $table->char('currency', 3);
            $table->decimal('unit_cost', 14, 4);
            $table->decimal('supplier_cost', 14, 4)->nullable();
            $table->date('effective_from');
            $table->text('notes')->nullable();
            $table->string('reference', 120)->nullable();
            $table->string('source', 20);                 // manual | import
            $table->foreignId('import_batch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // Corrections supersede; history is never rewritten
            $table->timestamp('superseded_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('product_costs')->nullOnDelete();
            $table->string('change_reason', 500)->nullable();
            // product|marketplace|effective_from while active, null once superseded (unique among active)
            $table->string('active_key', 60)->nullable()->unique();
            $table->timestamps();
            $table->index(['product_id', 'effective_from']);
            $table->index(['client_id', 'superseded_at']);
        });

        Schema::create('amazon_fee_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('market', 2);
            $table->string('category', 40);
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('amount', 14, 4); // + charge, − credit
            $table->char('currency', 3);
            $table->string('reference_type', 20)->nullable(); // order | sku | asin | settlement | other
            $table->string('reference', 120)->nullable();
            $table->text('notes')->nullable();
            $table->string('source_description', 200)->nullable();
            // active | superseded | void
            $table->string('status', 12)->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->unsignedBigInteger('root_id')->nullable(); // first version of this entry
            $table->foreignId('supersedes_id')->nullable()->constrained('amazon_fee_entries')->nullOnDelete();
            $table->string('change_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['client_id', 'market', 'period_start', 'status']);
            $table->index('root_id');
        });

        Schema::create('audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name');
            $table->string('event', 40);
            $table->string('subject_type', 40);
            $table->unsignedBigInteger('subject_id');
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at');
            $table->index(['client_id', 'subject_type', 'subject_id']);
            $table->index(['client_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_events');
        Schema::dropIfExists('amazon_fee_entries');
        Schema::dropIfExists('product_costs');
        Schema::dropIfExists('marketplace_period_metrics');
        Schema::dropIfExists('marketplace_daily_metrics');
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('import_batches');
    }
};
