<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\SupportTicket;
use App\Modules\Clients\Models\SupportWidget;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Projects\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Support section of a project: widget settings and incoming tickets. */
final class ProjectSupportController
{
    public function show(string $slug): Response
    {
        $ws = StaffAccess::workspace();
        $project = $this->project($slug);
        $widget = SupportWidget::query()->where('project_id', $project->id)->first();

        $canManage = in_array(StaffAccess::role($ws), ['owner', 'admin', 'member'], true);

        // The signing secret is shown once, right after it is created or
        // rotated, and only to someone who can manage the widget (a guest's
        // visit neither sees it nor burns the one-time reveal); afterwards
        // only a rotation reveals a new one.
        $secret = null;
        if ($canManage && $widget !== null && ! $widget->secret_revealed) {
            $secret = $widget->secret;
            $widget->forceFill(['secret_revealed' => true])->save();
        }

        $tickets = SupportTicket::query()
            ->whereHas('issue', fn ($q) => $q->where('project_id', $project->id)->whereNull('deleted_at'))
            ->with(['issue' => fn ($q) => $q->with(['team' => fn ($t) => $t->withoutGlobalScopes(), 'workflowState:id,name,type,color'])])
            ->latest()
            ->limit(200)
            ->get()
            ->map(fn (SupportTicket $t) => [
                'id' => $t->id,
                'identifier' => $t->issue->identifier(),
                'title' => $t->issue->title,
                'kind' => $t->kind,
                'state' => $t->issue->workflowState?->only(['name', 'type', 'color']),
                'reporter' => $t->reporter_name ?: $t->reporter_email,
                'verified' => $t->verified,
                'created_at' => $t->created_at?->toIso8601String(),
            ]);

        return Inertia::render('projects/Support', [
            'project' => ['slug' => $project->slug, 'name' => $project->name],
            'teams' => $project->teams()->get(['teams.id', 'teams.name', 'teams.key']),
            'widget' => $widget === null ? null : [
                'public_key' => $widget->public_key,
                'team_id' => $widget->team_id,
                'allowed_origins' => $widget->allowed_origins,
                'enabled' => $widget->enabled,
                'secret' => $secret,
                'script_url' => url('/widget/v1.js'),
            ],
            'tickets' => $tickets,
            'can_manage' => $canManage,
        ]);
    }

    public function store(Request $request, string $slug): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);
        $project = $this->project($slug);

        $data = $request->validate([
            'team_id' => ['required', 'integer'],
            'allowed_origins' => ['required', 'string', 'max:4000'],
            'enabled' => ['sometimes', 'boolean'],
        ], [], ['team_id' => 'equipo', 'allowed_origins' => 'orígenes permitidos']);

        if (! $project->teams()->where('teams.id', $data['team_id'])->exists()) {
            throw ValidationException::withMessages(['team_id' => 'Elige uno de los equipos del proyecto.']);
        }

        $origins = collect(preg_split('/[\s,]+/', $data['allowed_origins']) ?: [])
            ->map(fn ($o) => rtrim(trim($o), '/'))->filter()->unique()->values();
        $invalid = $origins->reject(fn ($o) => preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $o) === 1
            || preg_match('#^http://(localhost|127\.0\.0\.1)(:\d+)?$#', $o) === 1);
        if ($origins->isEmpty() || $invalid->isNotEmpty()) {
            throw ValidationException::withMessages([
                'allowed_origins' => 'Indica orígenes completos, uno por línea, sin ruta: https://app.cliente.com',
            ]);
        }

        $widget = SupportWidget::query()->firstOrNew(['project_id' => $project->id]);
        if (! $widget->exists) {
            $widget->fill([
                'workspace_id' => $ws->id,
                'public_key' => 'wk_'.Str::lower(Str::random(32)),
                'secret' => Str::random(48),
                'secret_revealed' => false,
            ]);
        }
        $widget->fill([
            'team_id' => (int) $data['team_id'],
            'allowed_origins' => $origins->all(),
            'enabled' => $data['enabled'] ?? true,
        ])->save();

        Toast::success('Widget de soporte guardado.');

        return back();
    }

    public function rotate(string $slug): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);
        $widget = SupportWidget::query()->where('project_id', $this->project($slug)->id)->firstOrFail();

        DB::transaction(fn () => $widget->forceFill(['secret' => Str::random(48), 'secret_revealed' => false])->save());
        Toast::warning('Nueva clave de firma generada: actualízala en el servidor de la app del cliente. La anterior deja de funcionar.');

        return back();
    }

    private function project(string $slug): Project
    {
        return Project::query()->where('workspace_id', StaffAccess::workspace()->id)->where('slug', $slug)->firstOrFail();
    }
}
