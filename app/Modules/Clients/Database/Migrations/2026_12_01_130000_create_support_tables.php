<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One embeddable support widget per project.
        Schema::create('support_widgets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->unique()->constrained()->cascadeOnDelete();
            // Team whose triage receives the tickets (one of the project's teams).
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->string('public_key', 64)->unique();
            // HMAC secret for signed identities; encrypted at rest.
            $table->text('secret');
            $table->boolean('secret_revealed')->default(false);
            $table->json('allowed_origins');
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('support_widget_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 16); // incidencia | duda | mejora
            $table->string('reporter_name')->nullable();
            $table->string('reporter_email')->nullable();
            $table->string('reporter_external_id')->nullable();
            // Identity signed by the client's backend (vs typed in the form).
            $table->boolean('verified')->default(false);
            $table->string('page_url', 2048)->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->string('app_version', 64)->nullable();
            $table->string('viewport', 32)->nullable();
            $table->timestamps();
        });

        Schema::create('support_ticket_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            $table->string('original_name');
            $table->string('mime', 64);
            $table->unsignedInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_ticket_files');
        Schema::dropIfExists('support_tickets');
        Schema::dropIfExists('support_widgets');
    }
};
