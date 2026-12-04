<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Clients become a small CRM: a lead or a client (archived stays
 * `archived_at`), an optional contact person for companies, an email that a
 * fresh lead may not have yet, and links to the teams that work for them
 * (projects already link through projects.client_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table): void {
            $table->string('status', 16)->default('cliente')->after('type');
            $table->string('contact_name', 200)->nullable()->after('company_name');
            $table->string('email')->nullable()->change();
        });

        Schema::create('client_team', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('client_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['client_id', 'team_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_team');

        Schema::table('clients', function (Blueprint $table): void {
            $table->dropColumn(['status', 'contact_name']);
        });
    }
};
