<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenancy: marketplaces (reference data), clients (the tenant boundary) and which users
 * may access which clients. Every reporting table below carries client_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplaces', function (Blueprint $table) {
            $table->string('code', 2)->primary(); // US, UK, CA, AU
            $table->string('name');
            $table->char('currency', 3);
            // Fixed rate used to roll marketplaces up to USD. Replace with daily rates later.
            $table->decimal('usd_rate', 12, 6);
            $table->timestamps();
        });

        Schema::create('clients', function (Blueprint $table) {
            $table->id();
            // Public identifier used by the API (?client=wavesrx)
            $table->string('slug', 40)->unique();
            $table->string('name');
            $table->string('timezone', 64);
            $table->boolean('is_demo')->default(false);
            $table->timestamps();
        });

        Schema::create('client_marketplaces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->foreign('marketplace')->references('code')->on('marketplaces');
            $table->unique(['client_id', 'marketplace']);
        });

        Schema::create('client_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'user_id']);
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_user');
        Schema::dropIfExists('client_marketplaces');
        Schema::dropIfExists('clients');
        Schema::dropIfExists('marketplaces');
    }
};
