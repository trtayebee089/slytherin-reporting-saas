<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team work: goals, alerts and rules, review documents (sections, versions, comments),
 * workspace tasks, marketplace notes and the activity feed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('monthly_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->char('month', 7); // YYYY-MM
            $table->decimal('sales_target', 14, 2);
            $table->decimal('margin_target', 6, 4);
            $table->decimal('tacos_ceiling', 6, 4);
            $table->timestamps();
            $table->unique(['client_id', 'marketplace', 'month']);
        });

        // Agency-wide rules (the UI manages one rule set for every client)
        Schema::create('alert_rules', function (Blueprint $table) {
            $table->id();
            $table->string('public_id', 64)->unique(); // the client-generated id, e.g. rule_tacos
            $table->string('name');
            $table->string('metric', 20);
            $table->string('condition', 10);
            $table->decimal('threshold', 14, 4);
            $table->string('marketplace', 3)->default('ALL');
            $table->string('channel', 10);
            $table->string('severity', 10);
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_triggered_at')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('alert_rule_id')->nullable()->constrained()->nullOnDelete();
            // Stable key of the condition that raised the alert; stops duplicates on re-evaluation
            $table->string('fingerprint', 64);
            $table->string('severity', 10);
            $table->string('source', 12);
            $table->string('title');
            $table->text('description');
            $table->foreignId('owner_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 10)->default('open');
            $table->boolean('is_read')->default(false);
            $table->date('snoozed_until')->nullable();
            $table->json('metric')->nullable(); // evidence chart: name, format, threshold, series
            $table->timestamps();
            $table->unique(['client_id', 'fingerprint']);
            $table->index(['client_id', 'status', 'severity']);
        });

        Schema::create('review_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('type', 7); // weekly | monthly
            $table->date('period_from');
            $table->date('period_to');
            $table->json('recipients')->nullable();
            $table->timestamps();
            $table->unique(['client_id', 'type', 'period_from', 'period_to'], 'rd_client_type_period_unique');
        });

        Schema::create('review_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_document_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->string('status', 10)->default('draft');
            $table->mediumText('narrative_html')->nullable();
            $table->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('updated_by_name')->default('System draft');
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('approved_by_name')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['review_document_id', 'marketplace']);
        });

        Schema::create('review_section_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_section_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->unsignedInteger('number');
            $table->string('summary');
            $table->string('status', 10);
            $table->mediumText('narrative_html')->nullable();
            $table->timestamp('created_at');
            $table->unique(['review_section_id', 'number']);
        });

        Schema::create('review_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_section_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('review_comments')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->text('body');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->index(['review_section_id', 'created_at']);
        });

        Schema::create('workspace_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2)->nullable();
            $table->string('title');
            $table->string('status', 12)->default('todo');
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('due_date');
            $table->string('priority', 8)->default('normal');
            $table->json('tags')->nullable();
            $table->string('clickup_url', 500)->nullable();
            $table->string('clickup_task_id', 64)->nullable();
            $table->double('sort_order')->default(0); // fractional: the board drops a card between two neighbours
            $table->timestamps();
            $table->index(['client_id', 'status', 'sort_order']);
            $table->unique(['client_id', 'clickup_task_id']);
        });

        Schema::create('marketplace_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('marketplace', 2);
            $table->text('body');
            $table->foreignId('updated_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('updated_by_name');
            $table->timestamps();
            $table->unique(['client_id', 'marketplace']);
        });

        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name');
            $table->string('action', 60);
            $table->string('target');
            $table->string('icon', 60);
            $table->timestamp('created_at');
            $table->index(['client_id', 'created_at']);
        });

        Schema::create('ask_queries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('question', 500);
            $table->string('intent', 30);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ask_queries');
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('marketplace_notes');
        Schema::dropIfExists('workspace_tasks');
        Schema::dropIfExists('review_comments');
        Schema::dropIfExists('review_section_versions');
        Schema::dropIfExists('review_sections');
        Schema::dropIfExists('review_documents');
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('alert_rules');
        Schema::dropIfExists('monthly_goals');
    }
};
