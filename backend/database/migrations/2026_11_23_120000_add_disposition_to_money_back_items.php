<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Disposition of the returned / found unit, as the team records it in the Money Back sheet
 * (SELLABLE, Unsellable, Customer-Damaged, Defective, Carrier-Damaged). Case statuses gained the
 * sheet's outcomes (Inventory Found, Wait for 60 days, Returnless Resolution, Partial Refund…);
 * case_status is a plain string, so they need no schema change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('money_back_items', function (Blueprint $table) {
            $table->string('disposition', 20)->nullable()->after('case_id');
            $table->index(['client_id', 'report_type', 'case_id']);
        });
    }

    public function down(): void
    {
        Schema::table('money_back_items', function (Blueprint $table) {
            $table->dropIndex(['client_id', 'report_type', 'case_id']);
            $table->dropColumn('disposition');
        });
    }
};
