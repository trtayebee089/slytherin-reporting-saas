<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Target Planner: monthly target plans per client and marketplace scope (a marketplace code or
 * ALL), split into performance periods (default 1–10, 11–20, 21–end), with one value per period
 * and metric, a change history and notes. Targets never touch the reporting fact tables: actual
 * performance is always read from them at query time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            // A marketplace code (US, UK…) or ALL; ALL plans are in USD like the ALL reports
            $table->string('marketplace', 3);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->char('currency', 3);
            // Last day of each period but the final one (e.g. [10, 20]); kept per plan so a
            // later change of the default never rewrites an existing plan
            $table->json('period_end_days');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['client_id', 'marketplace', 'year', 'month'], 'target_plans_scope_month');
        });

        Schema::create('target_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('period_number');
            $table->date('start_date');
            $table->date('end_date');
            $table->timestamps();
            $table->unique(['target_plan_id', 'period_number']);
        });

        Schema::create('target_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('target_period_id')->constrained()->cascadeOnDelete();
            $table->string('metric', 32);
            // Money in the plan's currency, counts, or ratios as fractions (0.25 = 25 %)
            $table->decimal('value', 18, 4);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['target_period_id', 'metric']);
            $table->index(['target_plan_id', 'metric']);
        });

        // Append-only audit trail of every target change
        Schema::create('target_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('period_number')->nullable();
            $table->string('metric', 32)->nullable();
            // created | updated | removed | copied | plan_created
            $table->string('action', 20);
            $table->decimal('old_value', 18, 4)->nullable();
            $table->decimal('new_value', 18, 4)->nullable();
            $table->string('reason', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['target_plan_id', 'created_at']);
        });

        Schema::create('target_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('period_number')->nullable();
            $table->string('metric', 32)->nullable();
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name');
            $table->timestamps();
            $table->index(['target_plan_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_notes');
        Schema::dropIfExists('target_changes');
        Schema::dropIfExists('target_values');
        Schema::dropIfExists('target_periods');
        Schema::dropIfExists('target_plans');
    }
};
