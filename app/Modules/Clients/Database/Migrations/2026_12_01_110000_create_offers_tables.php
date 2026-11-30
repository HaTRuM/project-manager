<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An offer (presupuesto) sent to a client, made of packages the
        // client accepts or rejects one by one.
        Schema::create('offers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->string('number', 16); // 2026-001, per workspace
            $table->string('title');
            $table->text('intro')->nullable();
            $table->string('status', 16)->default('draft'); // draft | sent
            $table->unsignedTinyInteger('vat_rate')->default(21);
            $table->date('valid_until')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['workspace_id', 'number']);
        });

        Schema::create('offer_packages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('offer_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_cents'); // before VAT
            $table->unsignedSmallInteger('lead_time_days')->nullable(); // plazo
            $table->unsignedInteger('position')->default(0);
            // Development order chosen by the team among accepted packages.
            $table->unsignedInteger('dev_priority')->nullable();
            $table->string('status', 16)->default('pending'); // pending | accepted | rejected
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            // Frozen copy of what the client was offered (set on send).
            $table->json('snapshot')->nullable();
            $table->timestamps();
        });

        Schema::create('offer_package_issue', function (Blueprint $table): void {
            $table->foreignId('offer_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('issue_id')->constrained()->cascadeOnDelete();
            $table->primary(['offer_package_id', 'issue_id']);
            $table->index('issue_id');
        });

        Schema::create('offer_package_dependencies', function (Blueprint $table): void {
            $table->foreignId('offer_package_id')->constrained()->cascadeOnDelete();
            $table->foreignId('depends_on_package_id')->constrained('offer_packages')->cascadeOnDelete();
            $table->primary(['offer_package_id', 'depends_on_package_id'], 'offer_package_deps_primary');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('offer_package_dependencies');
        Schema::dropIfExists('offer_package_issue');
        Schema::dropIfExists('offer_packages');
        Schema::dropIfExists('offers');
    }
};
