<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data connections per client and a log of sync runs. Credentials are deliberately not stored
 * here yet: the integration workstreams will add encrypted credential storage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            // amazon_sp_api | amazon_ads | clickup | google_sheets
            $table->string('provider', 20);
            $table->string('status', 15)->default('not_connected');
            $table->timestamp('last_sync_at')->nullable();
            $table->string('detail', 500)->nullable();
            $table->json('accounts')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'provider']);
        });

        Schema::create('sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 20);
            $table->string('marketplace', 2)->nullable();
            $table->string('status', 10); // running | succeeded | failed
            $table->date('data_through')->nullable();
            $table->unsignedInteger('rows_upserted')->default(0);
            $table->text('error')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->index(['client_id', 'provider', 'marketplace', 'finished_at'], 'sync_runs_lookup_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_runs');
        Schema::dropIfExists('data_connections');
    }
};
