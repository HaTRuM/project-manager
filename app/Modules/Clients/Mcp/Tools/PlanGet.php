<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Support\DevelopmentPlan;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'The development plan: every package the clients ACCEPTED, in the order it should be built '
    .'(dependencies first, then the team\'s priority). Each package has a status — ready, in_progress, '
    .'blocked (with `blocked_reason`: which package it waits for and whether that one is unfinished or '
    .'not yet accepted by the client) or done — and its task progress. Tasks of a blocked package cannot '
    .'be started or put in a sprint. Filter by `client` (words of the name). Starts with a short Spanish '
    .'`summary` to read aloud.'
)]
class PlanGet extends Tool
{
    use ResolvesWorkspace;
    use SpeaksClientsDomain;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'client' => 'nullable|string|max:200',
            'include_done' => 'nullable|boolean',
        ])->validate();

        $rows = app(DevelopmentPlan::class)->forWorkspace($workspace);

        $clientName = null;
        if (trim((string) ($data['client'] ?? '')) !== '') {
            [$client, $error] = $this->resolveClient($workspace, (string) $data['client']);
            if ($client === null) {
                return Response::error((string) $error);
            }
            $offerIds = Offer::query()->withoutGlobalScopes()
                ->where('workspace_id', $workspace->id)
                ->where('client_id', $client->id)
                ->pluck('id')
                ->all();
            $rows = $rows->filter(fn (array $r): bool => in_array($r['offer']['id'], $offerIds, true));
            $clientName = $client->displayName();
        }

        if (! ($data['include_done'] ?? false)) {
            $rows = $rows->reject(fn (array $r): bool => $r['status'] === 'done');
        }

        $packages = $rows->values()->map(fn (array $r, int $i): array => [
            'order' => $i + 1,
            'id' => $r['id'],
            'title' => $r['title'],
            'client' => $r['client'],
            'offer' => $r['offer']['number'],
            'status' => $r['status'],
            'blocked_reason' => $this->blockedReason($r['blocked_by']),
            'progress' => $r['progress'],
            'lead_time_days' => $r['lead_time_days'],
            'price_cents' => $r['price_cents'],
        ])->all();

        return Response::json([
            'summary' => $this->summary($packages, $clientName),
            'count' => count($packages),
            'packages' => $packages,
        ]);
    }

    /** @param  list<array<string, mixed>>  $packages */
    private function summary(array $packages, ?string $clientName): string
    {
        $for = $clientName !== null ? " de {$clientName}" : '';
        if ($packages === []) {
            return "No hay paquetes aceptados pendientes de desarrollar{$for}.";
        }

        $lines = array_map(fn (array $p): string => "{$p['order']}. {$p['title']}"
            .($clientName === null && $p['client'] ? " ({$p['client']})" : '')
            .': '.$this->packageStatusLabel($p['status'])
            .($p['blocked_reason'] ? ", {$p['blocked_reason']}" : '')
            .($p['progress']['total'] > 0 ? ", {$p['progress']['completed']} de {$p['progress']['total']} tareas hechas" : ''),
            array_slice($packages, 0, 6));

        $blocked = count(array_filter($packages, fn (array $p): bool => $p['status'] === 'blocked'));
        $head = count($packages).' '.(count($packages) === 1 ? 'paquete' : 'paquetes')." en el plan{$for}"
            .($blocked > 0 ? ", {$blocked} bloqueado".($blocked > 1 ? 's' : '') : '').'.';
        $more = count($packages) > 6 ? ' Y '.(count($packages) - 6).' más.' : '';

        return $head.' '.implode('. ', $lines).'.'.$more;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->string()->description('Words of the client name (accents ignored), or its id.'),
            'include_done' => $schema->boolean()->description('Also list finished packages (default false).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
