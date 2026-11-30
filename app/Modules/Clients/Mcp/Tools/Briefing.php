<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\DevelopmentPlan;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use Carbon\CarbonInterface;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'What is on my plate — the one call for a spoken briefing ("¿qué tengo hoy?"). Returns a short '
    .'Spanish `summary` to read aloud as is, then compact data: my open tasks by priority, progress of '
    .'each team\'s current sprint, blocked packages of the development plan, comments clients wrote and '
    .'package decisions they made in the last `days` days (default 7), and sent offers still waiting for '
    .'the client. Follow up with issues-get, plan-get or offers-get for detail.'
)]
class Briefing extends Tool
{
    use ResolvesWorkspace;
    use SpeaksClientsDomain;

    private const ITEMS = 5;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'days' => 'nullable|integer|min:1|max:60',
        ])->validate();

        $days = (int) ($data['days'] ?? 7);
        $since = now()->subDays($days);
        $userId = (int) auth()->id();

        $myTasks = $this->myTasks($workspace, $userId);
        $sprints = $this->sprints($workspace);
        $blocked = $this->blockedPackages($workspace);
        $comments = $this->clientComments($workspace, $since);
        $decisions = $this->decisions($workspace, $since);
        $pending = $this->pendingOffers($workspace);

        return Response::json([
            'summary' => $this->summary($myTasks, $sprints, $blocked, $comments, $decisions, $pending, $days),
            'days' => $days,
            'my_tasks' => $myTasks,
            'sprints' => $sprints,
            'blocked_packages' => $blocked,
            'client_comments' => $comments,
            'decisions' => $decisions,
            'pending_offers' => $pending,
        ]);
    }

    /** @return array{count: int, items: list<array<string, mixed>>} */
    private function myTasks(Workspace $workspace, int $userId): array
    {
        $query = Issue::query()
            ->where('workspace_id', $workspace->id)
            ->where('assignee_user_id', $userId)
            ->whereNull('archived_at')
            ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']));

        $items = (clone $query)
            ->with(['team:id,key', 'workflowState:id,name', 'project:id,name'])
            ->orderByRaw('CASE WHEN priority = 0 THEN 5 ELSE priority END')
            ->orderBy('due_date')
            ->orderByDesc('updated_at')
            ->limit(self::ITEMS)
            ->get()
            ->map(fn (Issue $i): array => [
                'identifier' => $i->identifier(),
                'title' => $i->title,
                'priority' => $i->priority?->label(),
                'state' => $i->workflowState?->name,
                'project' => $i->project?->name,
                'due_date' => $i->due_date?->toDateString(),
            ])->all();

        return ['count' => $query->count(), 'items' => $items];
    }

    /** @return list<array<string, mixed>> */
    private function sprints(Workspace $workspace): array
    {
        $now = now();

        return Cycle::query()
            ->whereIn('team_id', Team::query()->where('workspace_id', $workspace->id)->select('id'))
            ->whereNull('completed_at')
            ->where('starts_at', '<=', $now)
            ->where('ends_at', '>=', $now)
            ->with('team:id,key')
            ->get()
            ->map(function (Cycle $c) use ($now): array {
                $issues = Issue::query()
                    ->where('cycle_id', $c->id)
                    ->whereNull('archived_at')
                    ->with('workflowState:id,type')
                    ->get(['id', 'workflow_state_id']);

                return [
                    'team' => $c->team?->key,
                    'number' => $c->number,
                    'name' => $c->name ?: 'Sprint '.$c->number,
                    'total' => $issues->count(),
                    'completed' => $issues->filter(fn (Issue $i): bool => $i->workflowState?->type === 'completed')->count(),
                    'days_left' => (int) ceil($now->diffInDays($c->ends_at, false)),
                ];
            })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    private function blockedPackages(Workspace $workspace): array
    {
        return app(DevelopmentPlan::class)->forWorkspace($workspace)
            ->where('status', 'blocked')
            ->map(fn (array $r): array => [
                'title' => $r['title'],
                'client' => $r['client'],
                'offer' => $r['offer']['number'],
                'blocked_reason' => $this->blockedReason($r['blocked_by']),
            ])->values()->all();
    }

    /** @return array{count: int, items: list<array<string, mixed>>} */
    private function clientComments(Workspace $workspace, CarbonInterface $since): array
    {
        $query = Comment::query()
            ->where('created_at', '>=', $since)
            ->whereHas('issue', fn ($q) => $q->where('workspace_id', $workspace->id))
            ->whereHas('user', fn ($q) => $q->whereIn('client_id', Client::query()->withoutGlobalScopes()
                ->where('workspace_id', $workspace->id)->select('id')));

        $items = (clone $query)
            ->with(['user:id,name,client_id', 'issue' => fn ($q) => $q->with('team:id,key')])
            ->latest()
            ->limit(self::ITEMS)
            ->get();

        $clients = Client::query()->withoutGlobalScopes()
            ->whereIn('id', $items->pluck('user.client_id')->filter()->unique())
            ->get()
            ->keyBy('id');

        return [
            'count' => $query->count(),
            'items' => $items->map(fn (Comment $c): array => [
                'identifier' => $c->issue?->identifier(),
                'title' => $c->issue?->title,
                'client' => $clients->get($c->user?->client_id)?->displayName(),
                'author' => $c->user?->name,
                'excerpt' => Str::limit(trim((string) $c->body), 140),
                'created_at' => $c->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function decisions(Workspace $workspace, CarbonInterface $since): array
    {
        return OfferPackage::query()
            ->whereIn('status', [OfferPackage::ACCEPTED, OfferPackage::REJECTED])
            ->where('decided_at', '>=', $since)
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $workspace->id))
            ->with(['offer' => fn ($q) => $q->withoutGlobalScopes()->with(['client' => fn ($c) => $c->withoutGlobalScopes()])])
            ->orderByDesc('decided_at')
            ->limit(10)
            ->get()
            ->map(fn (OfferPackage $p): array => [
                'package' => $p->title,
                'status' => $p->status,
                'offer' => $p->offer->number,
                'client' => $p->offer->client?->displayName(),
                'price_cents' => $p->price_cents,
                'decided_at' => $p->decided_at?->toDateString(),
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    private function pendingOffers(Workspace $workspace): array
    {
        return Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->where('status', Offer::SENT)
            ->with(['client' => fn ($q) => $q->withoutGlobalScopes(), 'packages:id,offer_id,status,price_cents'])
            ->orderBy('sent_at')
            ->get()
            ->filter(fn (Offer $o): bool => $o->isOpen() && $o->packages->contains('status', OfferPackage::PENDING))
            ->map(fn (Offer $o): array => [
                'number' => $o->number,
                'title' => $o->title,
                'client' => $o->client?->displayName(),
                'pending' => $o->packages->where('status', OfferPackage::PENDING)->count(),
                'pending_cents' => (int) $o->packages->where('status', OfferPackage::PENDING)->sum('price_cents'),
                'sent_at' => $o->sent_at?->toDateString(),
                'valid_until' => $o->valid_until?->toDateString(),
            ])->values()->all();
    }

    /**
     * @param  array{count: int, items: list<array<string, mixed>>}  $tasks
     * @param  list<array<string, mixed>>  $sprints
     * @param  list<array<string, mixed>>  $blocked
     * @param  array{count: int, items: list<array<string, mixed>>}  $comments
     * @param  list<array<string, mixed>>  $decisions
     * @param  list<array<string, mixed>>  $pending
     */
    private function summary(array $tasks, array $sprints, array $blocked, array $comments, array $decisions, array $pending, int $days): string
    {
        $out = [];

        if ($tasks['count'] === 0) {
            $out[] = 'No tienes tareas abiertas.';
        } else {
            $top = array_map(fn (array $t): string => "{$t['identifier']} «{$t['title']}»"
                .($t['priority'] !== 'Sin prioridad' ? ' ('.Str::lower((string) $t['priority']).')' : ''),
                array_slice($tasks['items'], 0, 3));
            $out[] = ($tasks['count'] === 1 ? 'Tienes 1 tarea abierta' : "Tienes {$tasks['count']} tareas abiertas")
                .'. '.($tasks['count'] > 1 ? 'Lo primero: ' : '').implode(', ', $top).'.';
        }

        foreach ($sprints as $s) {
            $out[] = "{$s['name']} de {$s['team']}: {$s['completed']} de {$s['total']} tareas hechas, "
                .($s['days_left'] <= 0 ? 'termina hoy' : ($s['days_left'] === 1 ? 'queda 1 día' : "quedan {$s['days_left']} días")).'.';
        }

        if ($blocked !== []) {
            $out[] = 'Bloqueado en el plan: '.implode('; ', array_map(
                fn (array $b): string => "{$b['title']} ({$b['client']}), {$b['blocked_reason']}", $blocked)).'.';
        }

        $period = $days === 1 ? 'en el último día' : "en los últimos {$days} días";
        if ($comments['count'] > 0) {
            $byClient = collect($comments['items'])->groupBy('client')
                ->map(fn ($items, $client): string => "{$client} en ".$items->pluck('identifier')->unique()->implode(', '))
                ->implode('; ');
            $out[] = ($comments['count'] === 1 ? '1 comentario de cliente' : "{$comments['count']} comentarios de clientes")
                ." {$period}: {$byClient}.";
        }

        if ($decisions !== []) {
            $out[] = 'Decisiones de clientes: '.implode('; ', array_map(
                fn (array $d): string => "{$d['client']} ".($d['status'] === OfferPackage::ACCEPTED ? 'aceptó' : 'rechazó')
                    ." «{$d['package']}» del {$d['offer']}", $decisions)).'.';
        }

        if ($pending !== []) {
            $out[] = 'Esperando respuesta: '.implode('; ', array_map(
                fn (array $o): string => "{$o['number']} de {$o['client']}, {$o['pending']} "
                    .($o['pending'] === 1 ? 'paquete pendiente' : 'paquetes pendientes')
                    .' por '.$this->euros($o['pending_cents']), $pending)).'.';
        }

        if (count($out) === 1 && $tasks['count'] === 0) {
            $out[] = "Nada nuevo de clientes {$period}.";
        }

        return implode(' ', $out);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->description('How far back to look for client comments and decisions (default 7, max 60).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
