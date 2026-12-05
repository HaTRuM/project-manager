<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Questions on an issue that a human has to answer — usually asked by an
 * agent in a batch ("6 preguntas para Marco"). Each one is answered on its
 * own; when the last open one is answered the answers go back as a comment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('issue_questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->text('body');
            $table->json('options')->nullable(); // suggested answers, if the asker gave any
            $table->foreignId('asked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('answer')->nullable();
            $table->foreignId('answered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('reported_at')->nullable(); // answers sent back as a comment
            $table->timestamps();
            $table->index(['issue_id', 'answered_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('issue_questions');
    }
};
