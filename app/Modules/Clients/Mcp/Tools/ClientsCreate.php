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
    'Create a client or a lead (a person or company the team works or may work for). `name` is the '
    .'person\'s full name or the company name; `status` is lead or cliente (default cliente). `email` is '
    .'required for a cliente, optional for a lead. Link it to projects (slug or name) and teams (key such '
    .'as LAM, JAN). A project belongs to one client: one that already has another client is refused, never '
    .'taken over. Returns the client and a short Spanish `summary` to read aloud. Check clients-list first '
    .'to avoid duplicates; change an existing one with clients-update.'
)]
class ClientsCreate extends Tool
{
    use ResolvesWorkspace;
    use WritesClients;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (! $this->canWriteClients($workspace, (int) auth()->id())) {
            return Response::error('Los invitados no pueden crear clientes.');
        }

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:200',
            'type' => ['nullable', Rule::in([Client::TYPE_PERSON, Client::TYPE_COMPANY])],
            'status' => ['nullable', Rule::in([Client::STATUS_LEAD, Client::STATUS_CLIENT])],
            'email' => [
                'nullable', 'email', 'max:255',
                Rule::requiredIf(fn (): bool => ($request->get('status') ?? Client::STATUS_CLIENT) === Client::STATUS_CLIENT),
                Rule::unique('clients', 'email')->where('workspace_id', $workspace->id),
            ],
            'phone' => 'nullable|string|max:32',
            'contact_name' => 'nullable|string|max:200',
            'tax_id' => 'nullable|string|max:32',
            'notes' => 'nullable|string|max:5000',
            'projects' => 'nullable|array|max:50',
            'projects.*' => 'string|max:200',
            'teams' => 'nullable|array|max:50',
            'teams.*' => 'string|max:100',
        ], [
            'email.required' => 'Falta el email: un cliente lo necesita (un lead puede ir sin él).',
            'email.unique' => 'Ya hay un cliente con ese email. Búscalo con clients-list y cámbialo con clients-update.',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$projects, $error] = $this->resolveProjects($workspace, $data['projects'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        [$teams, $error] = $this->resolveTeams($workspace, $data['teams'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        if (($conflict = $this->projectConflict($projects, null)) !== null) {
            return Response::error($conflict);
        }

        $type = $data['type'] ?? Client::TYPE_PERSON;

        $client = DB::transaction(function () use ($workspace, $data, $type, $projects, $teams): Client {
            $client = Client::query()->create([
                'workspace_id' => $workspace->id,
                'type' => $type,
                'status' => $data['status'] ?? Client::STATUS_CLIENT,
                'email' => $data['email'] ?? null,
                'phone' => $data['phone'] ?? null,
                'contact_name' => $type === Client::TYPE_COMPANY ? ($data['contact_name'] ?? null) : null,
                'tax_id' => $data['tax_id'] ?? null,
                'notes' => $data['notes'] ?? null,
            ] + $this->nameColumns($type, $data['name']));

            Project::query()->withoutGlobalScopes()->whereIn('id', $projects->pluck('id'))
                ->update(['client_id' => $client->id]);
            $client->teams()->sync($teams->pluck('id'));

            return $client;
        });

        $presented = $this->presentClient($client->fresh());
        $kind = $presented['status'] === Client::STATUS_LEAD ? 'Lead' : 'Cliente';

        return Response::json([
            'summary' => "{$kind} «{$presented['name']}» creado".$this->describeLinks($presented).'.',
            'client' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('Full name of the person, or the company name.')->required(),
            'type' => $schema->string()->enum([Client::TYPE_PERSON, Client::TYPE_COMPANY])->description('Default persona.'),
            'status' => $schema->string()->enum([Client::STATUS_LEAD, Client::STATUS_CLIENT])->description('Default cliente.'),
            'email' => $schema->string()->description('Required for a cliente; optional for a lead. Unique in the workspace.'),
            'phone' => $schema->string(),
            'contact_name' => $schema->string()->description('Contact person, for companies (ignored for a persona).'),
            'tax_id' => $schema->string()->description('NIF/CIF.'),
            'notes' => $schema->string(),
            'projects' => $schema->array()->items($schema->string())->description('Projects to link, by slug or name.'),
            'teams' => $schema->array()->items($schema->string())->description('Teams to link, by key (LAM, JAN) or name.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
