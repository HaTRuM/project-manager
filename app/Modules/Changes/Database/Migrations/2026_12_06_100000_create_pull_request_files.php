<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The files each pull request touches, fetched from GitHub when the PR
 * opens, gets new commits or merges. The change map, "what did this
 * delivery touch" and collisions between open branches all come from here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pull_request_files', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pull_request_id')->constrained('github_pull_requests')->cascadeOnDelete();
            $table->string('path', 1024);
            $table->char('path_hash', 40); // sha1(repo_id:path), for collision joins
            $table->string('previous_path', 1024)->nullable();
            $table->string('module', 191);
            $table->string('status', 16); // added|modified|removed|renamed|…
            $table->unsignedInteger('additions')->default(0);
            $table->unsignedInteger('deletions')->default(0);
            $table->boolean('is_test')->default(false);
            $table->boolean('is_noise')->default(false); // lockfiles, builds: left out of collisions and activity
            $table->index('path_hash');
            $table->index(['pull_request_id', 'module']);
        });

        Schema::table('github_pull_requests', function (Blueprint $table): void {
            $table->string('files_synced_sha', 64)->nullable();
            $table->boolean('files_synced_merged')->default(false);
            $table->timestamp('files_synced_at')->nullable();
            $table->boolean('files_truncated')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('github_pull_requests', function (Blueprint $table): void {
            $table->dropColumn(['files_synced_sha', 'files_synced_merged', 'files_synced_at', 'files_truncated']);
        });
        Schema::dropIfExists('pull_request_files');
    }
};
