<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Directing intent and checking quality: an issue states the result wanted
 * and its acceptance criteria; whoever does the work submits a delivery
 * (summary, preview, evidence per criterion, mockups/videos) and a human
 * approves it or sends it back. Variants of the same intent end in a
 * decision that records which one won and why.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_criteria', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->text('text');
            $table->timestamps();
            $table->index(['issue_id', 'position']);
        });

        Schema::create('deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('submitted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('summary');
            $table->string('preview_url', 1024)->nullable();
            $table->json('evidence')->nullable();
            $table->string('status', 16)->default('submitted'); // submitted|approved|returned|superseded
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('feedback')->nullable();
            $table->boolean('shared_with_client')->default(false);
            $table->string('client_verdict', 16)->nullable(); // approved|changes
            $table->text('client_note')->nullable();
            $table->timestamp('client_verdict_at')->nullable();
            $table->timestamps();
            $table->index(['issue_id', 'status']);
        });

        Schema::create('decisions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('chosen_issue_id')->nullable()->constrained('issues')->nullOnDelete();
            $table->foreignId('chosen_delivery_id')->nullable()->constrained('deliveries')->nullOnDelete();
            $table->text('rationale');
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('issues', function (Blueprint $table): void {
            $table->timestamp('in_review_since')->nullable()->after('waiting_reply_since');
            $table->string('appetite', 16)->nullable()->after('estimate'); // tarde|dia|semana
            $table->string('variant_label', 2)->nullable()->after('parent_issue_id'); // A, B, C… under the intent
        });
    }

    public function down(): void
    {
        Schema::table('issues', function (Blueprint $table): void {
            $table->dropColumn(['in_review_since', 'appetite', 'variant_label']);
        });
        Schema::dropIfExists('decisions');
        Schema::dropIfExists('deliveries');
        Schema::dropIfExists('issue_criteria');
    }
};
