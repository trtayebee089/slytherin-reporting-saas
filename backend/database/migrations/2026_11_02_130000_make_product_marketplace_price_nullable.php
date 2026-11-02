<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Products added by hand or from a catalog file may not have a known price yet. An unknown
 * price is stored as NULL (shown as "–"), never as an invented 0.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_marketplaces', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('product_marketplaces', function (Blueprint $table) {
            $table->decimal('price', 12, 2)->nullable(false)->default(0)->change();
        });
    }
};
