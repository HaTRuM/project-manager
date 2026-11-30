<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // persona: first_name + last_name; empresa: company_name.
            $table->enum('type', ['persona', 'empresa'])->default('persona');
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('company_name')->nullable();
            $table->string('tax_id', 32)->nullable();
            $table->string('email');
            $table->string('phone', 32)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'email']);
        });

        // A user with client_id set is a client contact: confined to the
        // portal and never a workspace member.
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('client_id')->nullable()->after('id')
                ->constrained('clients')->restrictOnDelete();
            // Revoked portal access. The account is kept so the client's
            // comments (cascade on users) survive.
            $table->timestamp('disabled_at')->nullable();
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignId('client_id')->nullable()->after('workspace_id')
                ->constrained('clients')->nullOnDelete();
        });

        // Comments are internal unless staff marks them for the client.
        // Comments written by a client are always 'client'.
        Schema::table('comments', function (Blueprint $table): void {
            $table->string('visibility', 16)->default('internal')->after('body');
        });

        Schema::create('client_invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            // sha256 of the token; the plain token only travels in the mail.
            $table->string('token_hash', 64)->unique();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_invitations');

        if (Schema::hasColumn('comments', 'visibility')) {
            Schema::table('comments', fn (Blueprint $t) => $t->dropColumn('visibility'));
        }
        if (Schema::hasColumn('projects', 'client_id')) {
            Schema::table('projects', function (Blueprint $t): void {
                $t->dropForeign(['client_id']);
                $t->dropColumn('client_id');
            });
        }
        if (Schema::hasColumn('users', 'client_id')) {
            Schema::table('users', function (Blueprint $t): void {
                $t->dropForeign(['client_id']);
                $t->dropColumn(['client_id', 'disabled_at']);
            });
        }

        Schema::dropIfExists('clients');
    }
};
