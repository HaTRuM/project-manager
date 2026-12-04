<?php

declare(strict_types=1);

namespace App\Modules\Agents\Http\Controllers;

use App\Models\User;
use App\Modules\Agents\Support\AgentProvisioner;
use App\Modules\Agents\Support\AgentQueue;
use App\Modules\Clients\Support\Toast;
use App\Modules\Issues\Models\Issue;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Support\WorkspaceRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * /agents: what every agent is doing (queued, working, waiting for you) for
 * everyone in the workspace, and — for owners and admins — creating
 * agents, their tokens and webhooks, and the standing instructions for
 * agents of the workspace.
 */
final class AgentController
{
    public function __construct(
        private readonly AgentProvisioner $provisioner,
        private readonly AgentQueue $queue,
    ) {}

    public function index(Request $request): Response
    {
        $ws = $this->workspace();
        $present = fn (Issue $i): array => [
            'identifier' => $i->identifier(),
            'title' => $i->title,
            'priority' => (int) ($i->priority?->value ?? 0),
            'state' => $i->workflowState ? ['name' => $i->workflowState->name, 'type' => $i->workflowState->type, 'color' => $i->workflowState->color] : null,
            'waiting_since' => $i->waiting_reply_since?->toIso8601String(),
        ];

        $lane = fn (User $u): array => [
            'id' => $u->id,
            'name' => $u->name,
            'is_agent' => (bool) $u->is_agent,
            'avatar' => $u->github_avatar_url,
            'description' => $u->agentProfile?->description,
            'last_seen_at' => $u->last_seen_at?->toIso8601String(),
            'webhook_url' => $u->is_agent ? $u->agentProfile?->webhook_url : null,
            'working' => $this->queue->working($ws, $u->id)->map($present)->values(),
            'waiting' => $this->queue->waiting($ws, $u->id)->map($present)->values(),
            'in_review' => $this->queue->inReview($ws, $u->id)->map($present)->values(),
            'queued' => $this->queue->queued($ws, $u->id)->take(30)->map($present)->values(),
        ];

        // Agents first, then the human teammates (not guests or clients).
        $agents = $this->agents($ws)->map($lane)->values();
        $people = User::query()
            ->where('is_agent', false)
            ->whereNull('disabled_at')
            ->whereNull('client_id')
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $ws->id)
                ->whereIn('role', ['owner', 'admin', 'member'])->select('user_id'))
            ->orderBy('name')
            ->get()
            ->map($lane)
            ->values();

        $confirmedAt = (int) $request->session()->get('auth.password_confirmed_at', 0);

        return Inertia::render('agents/Index', [
            'agents' => $agents,
            'people' => $people,
            'instructions' => $ws->agent_instructions,
            'can_manage' => WorkspaceRole::isAdmin($ws),
            'password_confirmed' => $confirmedAt > 0 && time() - $confirmedAt < (int) config('auth.password_timeout', 10800),
            'mcp_url' => url('/mcp'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $ws = $this->workspace();
        WorkspaceRole::ensureAdmin($ws, 'Solo los administradores pueden crear agentes.');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'description' => ['nullable', 'string', 'max:500'],
        ], [], ['name' => 'nombre', 'description' => 'descripción']);

        ['agent' => $agent, 'token' => $token] = $this->provisioner->create($ws, $request->user(), $data['name'], $data['description'] ?? null);
        $this->flashSecret($agent, 'token', $token);
        Toast::success("Agente «{$agent->name}» creado.");

        return back();
    }

    public function token(int $agent): RedirectResponse
    {
        $a = $this->agent($agent);
        $this->flashSecret($a, 'token', $this->provisioner->issueToken($a));
        Toast::success('Token nuevo generado. Los anteriores siguen activos hasta que los revoques.');

        return back();
    }

    public function revoke(int $agent): RedirectResponse
    {
        $a = $this->agent($agent);
        $this->provisioner->revokeTokens($a);
        Toast::success("Tokens de «{$a->name}» revocados: ya no puede conectarse hasta que generes otro.");

        return back();
    }

    public function webhook(Request $request, int $agent): RedirectResponse
    {
        $a = $this->agent($agent);
        $data = $request->validate(['webhook_url' => ['nullable', 'string', 'max:500']]);
        $secret = $this->provisioner->setWebhook($a, $data['webhook_url'] ?? null);
        if ($secret !== null) {
            $this->flashSecret($a, 'webhook_secret', $secret);
        }
        Toast::success($secret === null ? 'Webhook quitado.' : 'Webhook guardado.');

        return back();
    }

    public function update(Request $request, int $agent): RedirectResponse
    {
        $a = $this->agent($agent);
        $data = $request->validate([
            'description' => ['nullable', 'string', 'max:500'],
        ]);
        $a->agentProfile()->update(['description' => $data['description'] ?? null]);

        return back();
    }

    public function destroy(int $agent): RedirectResponse
    {
        $a = $this->agent($agent);
        $this->provisioner->disable($a);
        Toast::success("Agente «{$a->name}» desactivado. Su historial se conserva.");

        return back();
    }

    public function instructions(Request $request): RedirectResponse
    {
        $ws = $this->workspace();
        WorkspaceRole::ensureAdmin($ws, 'Solo los administradores pueden cambiar las instrucciones para agentes.');
        $data = $request->validate(['instructions' => ['nullable', 'string', 'max:20000']]);
        $ws->forceFill(['agent_instructions' => $data['instructions'] ?? null])->save();
        Toast::success('Instrucciones para agentes guardadas.');

        return back();
    }

    private function flashSecret(User $agent, string $kind, string $secret): void
    {
        Inertia::flash('agent_secret', ['agent_id' => $agent->id, 'agent' => $agent->name, 'kind' => $kind, 'value' => $secret]);
    }

    private function agents(Workspace $ws)
    {
        return User::query()
            ->where('is_agent', true)
            ->whereNull('disabled_at')
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $ws->id)->select('user_id'))
            ->with('agentProfile')
            ->orderBy('name')
            ->get();
    }

    private function agent(int $id): User
    {
        $ws = $this->workspace();
        WorkspaceRole::ensureAdmin($ws, 'Solo los administradores pueden gestionar agentes.');
        $agent = $this->agents($ws)->firstWhere('id', $id);
        abort_if($agent === null, 404);

        return $agent;
    }

    private function workspace(): Workspace
    {
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if (! $ws instanceof Workspace) {
            throw new NotFoundHttpException;
        }

        return $ws;
    }
}
