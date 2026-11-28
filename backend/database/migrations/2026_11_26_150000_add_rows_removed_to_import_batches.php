<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Re-uploading a report overrides it: rows an earlier import of the same report stored for the
 * file's dates that the new file no longer has are removed. The preview counts them and the
 * confirmed import records how many went (26 Nov 2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->unsignedInteger('rows_removed')->default(0)->after('rows_imported');
        });
    }

    public function down(): void
    {
        Schema::table('import_batches', function (Blueprint $table) {
            $table->dropColumn('rows_removed');
        });
    }
};
