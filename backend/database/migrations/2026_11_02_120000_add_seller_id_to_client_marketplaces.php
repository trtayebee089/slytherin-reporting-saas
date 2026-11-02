<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Amazon seller ID (merchant token) per client marketplace. Amazon issues one per region
 * account, so a client selling in US and UK can have two; US and CA usually share one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_marketplaces', function (Blueprint $table) {
            $table->string('seller_id', 20)->nullable()->after('marketplace');
        });
    }

    public function down(): void
    {
        Schema::table('client_marketplaces', function (Blueprint $table) {
            $table->dropColumn('seller_id');
        });
    }
};
