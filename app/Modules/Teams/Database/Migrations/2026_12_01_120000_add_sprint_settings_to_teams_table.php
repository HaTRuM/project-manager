<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('teams', function (Blueprint $table): void {
            // Sprint cadence used when creating the next sprint.
            $table->unsignedTinyInteger('sprint_length_weeks')->default(2);
            // ISO weekday the sprint starts on: 1 = lunes … 7 = domingo.
            $table->unsignedTinyInteger('sprint_start_weekday')->default(1);
        });
    }

    public function down(): void
    {
        Schema::table('teams', function (Blueprint $table): void {
            $table->dropColumn(['sprint_length_weeks', 'sprint_start_weekday']);
        });
    }
};
