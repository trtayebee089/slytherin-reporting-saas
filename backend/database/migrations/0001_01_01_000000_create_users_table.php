<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            // Null until an invited user sets a password through the reset flow
            $table->string('password')->nullable();
            // admin | team_lead | analyst | client_viewer (App\Enums\Role)
            $table->string('role', 20)->index();
            // active | invited | disabled (App\Enums\UserStatus)
            $table->string('status', 20)->default('active')->index();
            $table->string('avatar_url', 500)->nullable();
            // IANA timezone used by the UI for every date and time
            $table->string('timezone', 64)->default('Asia/Dhaka');
            // ALL | US | UK | CA | AU
            $table->string('default_marketplace', 3)->default('ALL');
            $table->json('notification_prefs')->nullable();
            $table->timestamp('last_active_at')->nullable();
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('users');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('sessions');
    }
};
