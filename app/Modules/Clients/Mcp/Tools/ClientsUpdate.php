<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\Client;
use App\Modules\Projects\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Change a client or lead. `client` is its id, or words of its name or email (several matches are an '
    .'error that lists them; nothing is guessed). Only the fields you pass change. `status`: lead, cliente '
    .'or archivado (archivado hides it from clients-list; lead or cliente brings it back). Links are '
    .'explicit: add_projects / remove_projects (slug or name) and add_teams / remove_teams (key such as LAM). '
    .'A project that belongs to another client is refused. Returns the client and a Spanish `summary`.'
)]
class ClientsUpdate extends Tool
{
    use ResolvesWorkspace;
    use WritesClients;

    private const STATUS_ARCHIVED = 'archivado';

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (! $this->canWriteClients($workspace, (int) auth()->id())) {
            return Response::error('Los invitados no pueden cambiar clientes.');
        }

        $reference = trim((string) $request->get('client', ''));
        if ($reference === '') {
            return Response::error('Falta `client`: su id o palabras de su nombre o email.');
        }
        [$client, $error] = $this->resolveClient($workspace, $reference);
        if ($client === null) {
            return Response::error($error);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'nullable|string|max:200',
            'type' => ['nullable', Rule::in([Client::TYPE_PERSON, Client::TYPE_COMPANY])],
            'status' => ['nullable', Rule::in([Client::STATUS_LEAD, Client::STATUS_CLIENT, self::STATUS_ARCHIVED])],
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::unique('clients', 'email')->where('workspace_id', $workspace->id)->ignore($client->id),
            ],
            'phone' => 'nullable|string|max:32',
            'contact_name' => 'nullable|string|max:200',
            'tax_id' => 'nullable|string|max:32',
            'notes' => 'nullable|string|max:5000',
            'add_projects' => 'nullable|array|max:50',
            'add_projects.*' => 'string|max:200',
            'remove_projects' => 'nullable|array|max:50',
            'remove_projects.*' => 'string|max:200',
            'add_teams' => 'nullable|array|max:50',
            'add_teams.*' => 'string|max:100',
            'remove_teams' => 'nullable|array|max:50',
            'remove_teams.*' => 'string|max:100',
        ], [
            'email.unique' => 'Ya hay otro cliente con ese email.',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$addProjects, $error] = $this->resolveProjects($workspace, $data['add_projects'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        [$removeProjects, $error] = $this->resolveProjects($workspace, $data['remove_projects'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        [$addTeams, $error] = $this->resolveTeams($workspace, $data['add_teams'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        [$removeTeams, $error] = $this->resolveTeams($workspace, $data['remove_teams'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        if (($conflict = $this->projectConflict($addProjects, $client)) !== null) {
            return Response::error($conflict);
        }
        $notOurs = $removeProjects->filter(fn (Project $p): bool => (int) $p->client_id !== $client->id);
        if ($notOurs->isNotEmpty()) {
            return Response::error('No están vinculados a '.$client->displayName().': '.$notOurs->pluck('name')->implode(', ').'.');
        }

        $type = $data['type'] ?? $client->type;
        $status = $data['status'] ?? null;
        $email = array_key_exists('email', $data) ? $data['email'] : $client->email;
        $staysClient = ($status === Client::STATUS_CLIENT) || ($status === null && $client->status === Client::STATUS_CLIENT);
        if ($staysClient && blank($email)) {
            return Response::error('Un cliente necesita email: pásalo en `email` o déjalo como lead.');
        }

        $changes = [];
        foreach (['email', 'phone', 'tax_id', 'notes'] as $field) {
            if (array_key_exists($field, $data)) {
                $changes[$field] = $data[$field];
            }
        }
        if (isset($data['type']) || isset($data['name'])) {
            $changes['type'] = $type;
            $changes += $this->nameColumns($type, $data['name'] ?? $client->displayName());
        }
        if ($type === Client::TYPE_COMPANY && array_key_exists('contact_name', $data)) {
            $changes['contact_name'] = $data['contact_name'];
        } elseif ($type === Client::TYPE_PERSON) {
            $changes['contact_name'] = null;
        }
        if ($status === self::STATUS_ARCHIVED) {
            $changes['archived_at'] = $client->archived_at ?? now();
        } elseif ($status !== null) {
            $changes['status'] = $status;
            $changes['archived_at'] = null;
        }

        DB::transaction(function () use ($client, $changes, $addProjects, $removeProjects, $addTeams, $removeTeams): void {
            $client->update($changes);

            Project::query()->withoutGlobalScopes()->whereIn('id', $addProjects->pluck('id'))
                ->update(['client_id' => $client->id]);
            Project::query()->withoutGlobalScopes()->whereIn('id', $removeProjects->pluck('id'))
                ->where('client_id', $client->id)
                ->update(['client_id' => null]);

            $client->teams()->syncWithoutDetaching($addTeams->pluck('id'));
            $client->teams()->detach($removeTeams->pluck('id'));
        });

        $presented = $this->presentClient($client->fresh());

        return Response::json([
            'summary' => "«{$presented['name']}» actualizado ({$presented['status']})".$this->describeLinks($presented).'.',
            'client' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->string()->description('Client id, or words of its name or email.')->required(),
            'name' => $schema->string()->description('New full name (persona) or company name (empresa).'),
            'type' => $schema->string()->enum([Client::TYPE_PERSON, Client::TYPE_COMPANY]),
            'status' => $schema->string()->enum([Client::STATUS_LEAD, Client::STATUS_CLIENT, self::STATUS_ARCHIVED]),
            'email' => $schema->string()->description('Required to make it (or keep it) a cliente.'),
            'phone' => $schema->string(),
            'contact_name' => $schema->string()->description('Contact person, for companies.'),
            'tax_id' => $schema->string()->description('NIF/CIF.'),
            'notes' => $schema->string(),
            'add_projects' => $schema->array()->items($schema->string())->description('Projects to link, by slug or name.'),
            'remove_projects' => $schema->array()->items($schema->string())->description('Projects to unlink.'),
            'add_teams' => $schema->array()->items($schema->string())->description('Teams to link, by key (LAM, JAN) or name.'),
            'remove_teams' => $schema->array()->items($schema->string())->description('Teams to unlink.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
