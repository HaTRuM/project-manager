<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI agents as first-class teammates: an agent is a user (is_agent) that is
 * a workspace member, never signs in to the web, and works through its own
 * MCP token. Plus the pieces to direct work to them: instructions for agents
 * (workspace and project), questions that wait for a human answer, and an
 * optional signed webhook per agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_agent')->default(false)->after('client_id');
            $table->timestamp('last_seen_at')->nullable();
        });

        Schema::create('agent_profiles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('description', 500)->nullable();
            $table->string('webhook_url', 500)->nullable();
            $table->text('webhook_secret')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('workspaces', function (Blueprint $table): void {
            $table->text('agent_instructions')->nullable();
        });
        Schema::table('projects', function (Blueprint $table): void {
            $table->text('agent_instructions')->nullable();
        });

        Schema::table('comments', function (Blueprint $table): void {
            $table->boolean('is_question')->default(false);
        });
        Schema::table('issues', function (Blueprint $table): void {
            $table->timestamp('waiting_reply_since')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('issues', fn (Blueprint $t) => $t->dropColumn('waiting_reply_since'));
        Schema::table('comments', fn (Blueprint $t) => $t->dropColumn('is_question'));
        Schema::table('projects', fn (Blueprint $t) => $t->dropColumn('agent_instructions'));
        Schema::table('workspaces', fn (Blueprint $t) => $t->dropColumn('agent_instructions'));
        Schema::dropIfExists('agent_profiles');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['is_agent', 'last_seen_at']));
    }
};
