<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Renames workflow states that still carry an English default name to the
 * Spanish name from docs/glosario.md. Only exact matches on the default name
 * (and its type) are rewritten, so a state a user renamed on purpose survives.
 */
return new class extends Migration
{
    /** @var list<array{type:string,en:string,es:string}> */
    private const RENAMES = [
        ['type' => 'triage', 'en' => 'Triage', 'es' => 'Por revisar'],
        ['type' => 'unstarted', 'en' => 'Todo', 'es' => 'Pendiente'],
        ['type' => 'started', 'en' => 'In Progress', 'es' => 'En curso'],
        ['type' => 'started', 'en' => 'In Review', 'es' => 'En revisión'],
        ['type' => 'completed', 'en' => 'Done', 'es' => 'Hecho'],
        ['type' => 'canceled', 'en' => 'Canceled', 'es' => 'Cancelada'],
    ];

    public function up(): void
    {
        foreach (self::RENAMES as $r) {
            DB::table('workflow_states')
                ->where('type', $r['type'])
                ->where('name', $r['en'])
                ->update(['name' => $r['es']]);
        }
    }

    public function down(): void
    {
        foreach (self::RENAMES as $r) {
            DB::table('workflow_states')
                ->where('type', $r['type'])
                ->where('name', $r['es'])
                ->update(['name' => $r['en']]);
        }
    }
};
