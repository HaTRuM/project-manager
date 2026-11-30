<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moves stored colours from the old indigo/Linear-like palette to the warm
 * AIMS palette. Only exact known defaults are rewritten, so a colour a user
 * picked on purpose survives.
 */
return new class extends Migration
{
    /** Old default entity colour (teams, projects, initiatives). */
    private const OLD_ENTITY = '#6366f1';

    private const NEW_ENTITY = '#c2552d';

    /**
     * Per workflow-state type: new colour => old defaults it replaces.
     * Started states are split: the first (in progress) goes amber, later
     * ones (in review) go petrol.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const STATES = [
        'triage' => ['#e09a1a' => ['#94a3b8', '#95a2b3', '#bec2c8']],
        'backlog' => ['#a8a29e' => ['#64748b', '#94a3b8', '#95a2b3', '#bec2c8']],
        'unstarted' => ['#8a837d' => ['#475569', '#94a3b8', '#95a2b3', '#bec2c8']],
        'started' => [
            '#d97706' => ['#facc15', '#f2c94c', '#fb923c'],
            '#2f7f8a' => ['#3b82f6', '#a855f7', '#10b981'],
        ],
        'completed' => ['#3f8f5f' => ['#10b981', '#5e6ad2']],
        'canceled' => ['#b0a59c' => ['#ef4444', '#94a3b8', '#95a2b3']],
    ];

    public function up(): void
    {
        foreach (['teams', 'projects', 'initiatives'] as $table) {
            DB::table($table)->whereRaw('LOWER(color) = ?', [self::OLD_ENTITY])
                ->update(['color' => self::NEW_ENTITY]);
        }

        foreach (self::STATES as $type => $map) {
            foreach ($map as $new => $olds) {
                DB::table('workflow_states')
                    ->where('type', $type)
                    ->whereIn(DB::raw('LOWER(color)'), $olds)
                    ->update(['color' => $new]);
            }
        }
    }

    public function down(): void
    {
        foreach (['teams', 'projects', 'initiatives'] as $table) {
            DB::table($table)->where('color', self::NEW_ENTITY)
                ->update(['color' => self::OLD_ENTITY]);
        }

        // Restore the first old default of each mapping (the pre-rebrand
        // provisioner value).
        foreach (self::STATES as $type => $map) {
            foreach ($map as $new => $olds) {
                DB::table('workflow_states')
                    ->where('type', $type)
                    ->where('color', $new)
                    ->update(['color' => $olds[0]]);
            }
        }
    }
};
