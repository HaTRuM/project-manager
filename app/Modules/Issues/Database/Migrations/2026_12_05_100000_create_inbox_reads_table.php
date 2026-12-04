<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Read state of the inbox: one row per (user, issue) once the user opens the
 * issue from the inbox; issue_id null = "marcar todo como leído" up to read_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_reads', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('issue_id')->nullable()->constrained()->cascadeOnDelete();
            $table->timestamp('read_at');
            $table->timestamps();

            $table->unique(['user_id', 'workspace_id', 'issue_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_reads');
    }
};
