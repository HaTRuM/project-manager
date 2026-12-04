<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\Offer;
use App\Modules\Projects\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'List the clients and leads (people or companies the team works or may work for): name, type, status '
    .'(lead, cliente, archivado), email, contact, their projects and teams, and '
    .'how many offers (presupuestos) they have. `query` narrows by words of the name or email, accents '
    .'ignored. Starts with a short Spanish `summary` to read aloud. Use offers-list / plan-get with the '
    .'client name for their offers and development plan.'
)]
class ClientsList extends Tool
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
            'query' => 'nullable|string|max:200',
            'include_archived' => 'nullable|boolean',
        ])->validate();

        $query = trim((string) ($data['query'] ?? ''));
        $clients = $this->workspaceClients($workspace, (bool) ($data['include_archived'] ?? false))
            ->when($query !== '', fn ($c) => $c->filter(
                fn (Client $client): bool => $this->matchesWords($client->displayName().' '.$client->email, $query)
            ))
            ->sortBy(fn (Client $c): string => $this->normalizeText($c->displayName()))
            ->values();

        $clients->load('teams');
        $ids = $clients->pluck('id')->all();
        $projects = Project::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_id', $ids)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'client_id', 'name'])
            ->groupBy('client_id');
        $offers = Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->whereIn('client_id', $ids)
            ->get(['id', 'client_id'])
            ->countBy('client_id');

        $rows = $clients->map(fn (Client $c): array => [
            'id' => $c->id,
            'name' => $c->displayName(),
            'type' => $c->type,
            'status' => $c->archived_at !== null ? 'archivado' : $c->status,
            'email' => $c->email,
            'phone' => $c->phone,
            'contact_name' => $c->contact_name,
            'archived' => $c->archived_at !== null,
            'teams' => $c->teams->sortBy('key')->pluck('key')->values()->all(),
            'projects' => ($projects[$c->id] ?? collect())->pluck('name')->values()->all(),
            'offers' => (int) ($offers[$c->id] ?? 0),
        ])->all();

        return Response::json([
            'summary' => $this->summary($rows, $query),
            'count' => count($rows),
            'clients' => $rows,
        ]);
    }

    /** @param  list<array<string, mixed>>  $rows */
    private function summary(array $rows, string $query): string
    {
        if ($rows === []) {
            return $query === '' ? 'No hay clientes todavía.' : "Ningún cliente coincide con «{$query}».";
        }

        $parts = array_map(function (array $r): string {
            $n = count($r['projects']);

            return $r['name'].($n > 0 ? ' ('.$n.' '.($n === 1 ? 'proyecto' : 'proyectos').')' : '');
        }, array_slice($rows, 0, 8));
        $more = count($rows) > 8 ? ' y '.(count($rows) - 8).' más' : '';
        $count = count($rows) === 1 ? '1 cliente' : count($rows).' clientes';

        return "{$count}: ".implode(', ', $parts)."{$more}.";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('Words of the client name or email (accents and case ignored).'),
            'include_archived' => $schema->boolean()->description('Also list archived clients (default false).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
