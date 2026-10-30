<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Raw Scale Insights daily columns that had no home yet (seen in the real US export):
 * VAT, recoverable VAT on fees, number of promotions, and Payout as exported (reference only).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_daily_metrics', function (Blueprint $table) {
            $table->decimal('vat', 18, 4)->nullable()->after('promotion_value');
            $table->decimal('recoverable_vat_on_fees', 18, 4)->nullable()->after('vat');
            $table->integer('promotions')->nullable()->after('recoverable_vat_on_fees');
            $table->decimal('payout', 18, 4)->nullable()->after('cost_of_goods');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_daily_metrics', function (Blueprint $table) {
            $table->dropColumn(['vat', 'recoverable_vat_on_fees', 'promotions', 'payout']);
        });
    }
};
