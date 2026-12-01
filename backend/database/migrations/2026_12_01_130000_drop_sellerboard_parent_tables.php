<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * The Sellerboard Dashboard "Products, group by parent" export is imported through the Products
 * report import into the per-ASIN facts (1 Dec 2026), so the separate parent-level tables of the
 * first version are not used. The active parent list (report_parents) stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('sellerboard_parent_metrics');
        Schema::dropIfExists('sellerboard_parent_imports');
    }

    public function down(): void
    {
        // Nothing to restore: the tables only held data the Products report import now stores
    }
};
