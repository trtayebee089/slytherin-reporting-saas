<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Inventory & operations snapshots (from SP-API once the integration exists).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->date('snapshot_date');
            $table->unsignedInteger('available')->default(0);
            $table->unsignedInteger('inbound')->default(0);
            $table->unsignedInteger('reserved')->default(0);
            $table->timestamps();
            $table->unique(['product_id', 'marketplace', 'snapshot_date'], 'inv_product_mp_date_unique');
            $table->index(['client_id', 'snapshot_date']);
        });

        Schema::create('fba_capacity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->date('month'); // first day of the month
            $table->decimal('limit_cubic_feet', 12, 2);
            // Actual use for the current month, projection for future months
            $table->decimal('used_cubic_feet', 12, 2)->nullable();
            $table->decimal('projected_cubic_feet', 12, 2)->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'marketplace', 'month']);
        });

        Schema::create('inbound_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->string('external_id', 40); // FBA shipment id
            $table->string('name');
            $table->string('status', 12);      // working | shipped | in_transit | receiving | closed
            $table->unsignedInteger('units');
            $table->unsignedInteger('skus');
            $table->date('created_on');
            $table->date('eta');
            $table->string('destination', 20);
            $table->timestamps();
            $table->unique(['client_id', 'external_id']);
            $table->index(['client_id', 'marketplace', 'eta']);
        });

        Schema::create('account_health_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->date('snapshot_date');
            $table->decimal('on_time_delivery_rate', 6, 4);
            $table->decimal('on_time_delivery_target', 6, 4);
            $table->decimal('late_shipment_rate', 6, 4);
            $table->decimal('late_shipment_target', 6, 4);
            $table->decimal('order_defect_rate', 6, 4);
            $table->unsignedInteger('compliance_issues')->default(0);
            $table->timestamps();
            $table->unique(['client_id', 'marketplace', 'snapshot_date'], 'ahs_client_mp_date_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_health_snapshots');
        Schema::dropIfExists('inbound_shipments');
        Schema::dropIfExists('fba_capacity');
        Schema::dropIfExists('inventory_snapshots');
    }
};
