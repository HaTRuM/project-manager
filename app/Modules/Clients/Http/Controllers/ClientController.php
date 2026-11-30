<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Models\ClientInvitation;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

final class ClientController
{
    public function index(): Response
    {
        $ws = StaffAccess::workspace();

        $clients = Client::query()
            ->where('workspace_id', $ws->id)
            ->withCount(['projects', 'users as contacts_count'])
            ->get()
            ->sortBy(fn (Client $c) => mb_strtolower($c->displayName()))
            ->values()
            ->map(fn (Client $c): array => [
                'id' => $c->id,
                'type' => $c->type,
                'name' => $c->displayName(),
                'email' => $c->email,
                'tax_id' => $c->tax_id,
                'projects_count' => (int) $c->projects_count,
                'contacts_count' => (int) $c->contacts_count,
                'archived' => $c->archived_at !== null,
            ]);

        return Inertia::render('clients/Index', [
            'clients' => $clients,
            'can_manage' => in_array(StaffAccess::role($ws), ['owner', 'admin', 'member'], true),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        StaffAccess::ensureCanManage($ws);

        $client = Client::query()->create(['workspace_id' => $ws->id] + $this->validated($request, $ws));

        Toast::success('Cliente creado.');

        return redirect()->route('clients.show', $client->id);
    }

    public function show(int $client): Response
    {
        $ws = StaffAccess::workspace();
        $c = $this->find($ws, $client);

        $projects = Project::query()
            ->where('workspace_id', $ws->id)
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'color', 'icon', 'client_id']);

        return Inertia::render('clients/Show', [
            'client' => [
                'id' => $c->id,
                'type' => $c->type,
                'name' => $c->displayName(),
                'first_name' => $c->first_name,
                'last_name' => $c->last_name,
                'company_name' => $c->company_name,
                'tax_id' => $c->tax_id,
                'email' => $c->email,
                'phone' => $c->phone,
                'notes' => $c->notes,
                'archived' => $c->archived_at !== null,
            ],
            'projects' => $projects->where('client_id', $c->id)->values()
                ->map(fn (Project $p) => $p->only(['id', 'name', 'slug', 'color', 'icon'])),
            'available_projects' => $projects->whereNull('client_id')->values()
                ->map(fn (Project $p) => $p->only(['id', 'name', 'slug', 'color', 'icon'])),
            'contacts' => User::query()->where('client_id', $c->id)->orderBy('name')->get(['id', 'name', 'email', 'created_at'])
                ->map(fn (User $u): array => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email]),
            'invitations' => ClientInvitation::query()
                ->where('client_id', $c->id)->whereNull('accepted_at')->where('expires_at', '>', now())
                ->orderByDesc('id')->get(['id', 'email', 'expires_at'])
                ->map(fn (ClientInvitation $i): array => ['id' => $i->id, 'email' => $i->email, 'expires_at' => $i->expires_at->toIso8601String()]),
            'can_manage' => in_array(StaffAccess::role($ws), ['owner', 'admin', 'member'], true),
            'can_invite' => in_array(StaffAccess::role($ws), ['owner', 'admin'], true),
        ]);
    }

    public function update(Request $request, int $client): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $c = $this->find($ws, $client);
        StaffAccess::ensureCanManage($ws);

        $c->update($this->validated($request, $ws, $c));

        Toast::success('Cliente actualizado.');

        return back();
    }

    public function archive(int $client): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $c = $this->find($ws, $client);
        StaffAccess::ensureCanManage($ws);

        $c->update(['archived_at' => $c->archived_at === null ? now() : null]);

        Toast::success($c->archived_at === null ? 'Cliente reactivado.' : 'Cliente archivado: sus contactos ya no pueden entrar al portal.');

        return back();
    }

    private function find(Workspace $ws, int $id): Client
    {
        return Client::query()->withoutGlobalScopes()
            ->where('workspace_id', $ws->id)
            ->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, Workspace $ws, ?Client $current = null): array
    {
        $data = $request->validate([
            'type' => ['required', Rule::in([Client::TYPE_PERSON, Client::TYPE_COMPANY])],
            'first_name' => ['required_if:type,persona', 'nullable', 'string', 'max:120'],
            'last_name' => ['required_if:type,persona', 'nullable', 'string', 'max:160'],
            'company_name' => ['required_if:type,empresa', 'nullable', 'string', 'max:200'],
            'tax_id' => ['nullable', 'string', 'max:32'],
            'email' => [
                'required', 'email', 'max:255',
                Rule::unique('clients', 'email')->where('workspace_id', $ws->id)->ignore($current?->id),
            ],
            'phone' => ['nullable', 'string', 'max:32'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], [], [
            'first_name' => 'nombre',
            'last_name' => 'apellidos',
            'company_name' => 'razón social',
            'tax_id' => 'NIF/CIF',
        ]);

        // Keep only the name fields that belong to the chosen type.
        if ($data['type'] === Client::TYPE_COMPANY) {
            $data['first_name'] = null;
            $data['last_name'] = null;
        } else {
            $data['company_name'] = null;
        }

        return $data;
    }
}
