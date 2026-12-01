<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The sheet's feedback columns: "BD Team Feedback on Advertising Performance" (agency staff)
 * and the client's feedback, one text per side for the account or a parent ASIN, for a period
 * or the whole month. Saving replaces the text; an empty text removes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('target_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('target_plan_id')->constrained()->cascadeOnDelete();
            // '' = the account block, else a parent ASIN
            $table->string('parent_asin', 10)->default('');
            // 0 = the whole month
            $table->unsignedTinyInteger('period_number')->default(0);
            // team | client
            $table->string('side', 10);
            $table->text('body');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('user_name');
            $table->timestamps();
            $table->unique(['target_plan_id', 'parent_asin', 'period_number', 'side'], 'target_feedback_slot');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('target_feedback');
    }
};
