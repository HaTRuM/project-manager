<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('issue_resources', function (Blueprint $table): void {
            // What a link is for: probar | diseno | documento. Null: just a link.
            $table->string('kind', 16)->nullable()->after('type');
        });
    }

    public function down(): void
    {
        Schema::table('issue_resources', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
