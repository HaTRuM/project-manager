<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Modules\Clients\Models\Client;
use App\Modules\Projects\Models\Project;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Collection;

/**
 * Shared by clients-create and clients-update: who may write, how spoken
 * references to projects and teams resolve, and the payload both return.
 * Nothing is guessed: an ambiguous or unknown reference is an error that
 * names the candidates, and nothing is written.
 */
trait WritesClients
{
    use SpeaksClientsDomain;

    /** Same rule as the web: owners, admins and members manage clients; guests only look. */
    protected function canWriteClients(Workspace $workspace, int $userId): bool
    {
        $role = WorkspaceMember::query()
            ->where('workspace_id', $workspace->id)
            ->where('user_id', $userId)
            ->value('role');

        return in_array($role, ['owner', 'admin', 'member'], true);
    }

    /**
     * Projects by slug, or by the words of their name.
     *
     * @param  list<string>  $references
     * @return array{0: Collection<int, Project>, 1: ?string}
     */
    protected function resolveProjects(Workspace $workspace, array $references): array
    {
        $projects = Project::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->whereNull('deleted_at')
            ->get(['id', 'name', 'slug', 'client_id']);

        $found = collect();
        foreach ($references as $reference) {
            $reference = trim($reference);
            $match = $projects->first(fn (Project $p): bool => strcasecmp($p->slug, $reference) === 0)
                ?? $projects->first(fn (Project $p): bool => $this->normalizeText($p->name) === $this->normalizeText($reference));

            if ($match === null) {
                $candidates = $projects->filter(fn (Project $p): bool => $this->matchesWords($p->name.' '.$p->slug, $reference));
                if ($candidates->count() > 1) {
                    return [collect(), "Varios proyectos coinciden con «{$reference}»: ".$candidates->pluck('name')->implode(', ').'. ¿Cuál?'];
                }
                $match = $candidates->first();
            }

            if ($match === null) {
                return [collect(), "Ningún proyecto coincide con «{$reference}». Usa projects-list para ver los nombres."];
            }

            $found->put($match->id, $match);
        }

        return [$found->values(), null];
    }

    /**
     * Teams by key (LAM) or by name.
     *
     * @param  list<string>  $references
     * @return array{0: Collection<int, Team>, 1: ?string}
     */
    protected function resolveTeams(Workspace $workspace, array $references): array
    {
        $teams = Team::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->get(['id', 'name', 'key']);

        $found = collect();
        foreach ($references as $reference) {
            $reference = trim($reference);
            $match = $teams->first(fn (Team $t): bool => strcasecmp($t->key, $reference) === 0)
                ?? $teams->first(fn (Team $t): bool => $this->normalizeText($t->name) === $this->normalizeText($reference));

            if ($match === null) {
                $candidates = $teams->filter(fn (Team $t): bool => $this->matchesWords($t->name, $reference));
                if ($candidates->count() > 1) {
                    return [collect(), "Varios equipos coinciden con «{$reference}»: ".$candidates->map(fn (Team $t) => "{$t->name} ({$t->key})")->implode(', ').'. ¿Cuál?'];
                }
                $match = $candidates->first();
            }

            if ($match === null) {
                $keys = $teams->pluck('key')->implode(', ');

                return [collect(), "Ningún equipo coincide con «{$reference}». Equipos: {$keys}."];
            }

            $found->put($match->id, $match);
        }

        return [$found->values(), null];
    }

    /**
     * A project belongs to one client: refuse to take it from another.
     *
     * @param  Collection<int, Project>  $projects
     */
    protected function projectConflict(Collection $projects, ?Client $client): ?string
    {
        $taken = $projects->filter(fn (Project $p): bool => $p->client_id !== null && (int) $p->client_id !== $client?->id);
        if ($taken->isEmpty()) {
            return null;
        }

        $owners = Client::query()->withoutGlobalScopes()->whereIn('id', $taken->pluck('client_id'))->get()->keyBy('id');
        $list = $taken->map(fn (Project $p): string => "«{$p->name}» ya es de ".($owners[$p->client_id]?->displayName() ?? 'otro cliente'))->implode('; ');

        return "{$list}. Desvincúlalo de ese cliente primero (clients-update con remove_projects).";
    }

    /**
     * Splits a spoken name into the columns of each type.
     *
     * @return array{first_name: ?string, last_name: ?string, company_name: ?string}
     */
    protected function nameColumns(string $type, string $name): array
    {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');

        if ($type === Client::TYPE_COMPANY) {
            return ['first_name' => null, 'last_name' => null, 'company_name' => $name];
        }

        $parts = explode(' ', $name, 2);

        return ['first_name' => $parts[0], 'last_name' => $parts[1] ?? null, 'company_name' => null];
    }

    protected function statusOf(Client $client): string
    {
        return $client->archived_at !== null ? 'archivado' : (string) $client->status;
    }

    /** @return array<string, mixed> */
    protected function presentClient(Client $client): array
    {
        $client->loadMissing('teams');
        $projects = Project::query()->withoutGlobalScopes()
            ->where('client_id', $client->id)
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['name', 'slug']);

        return [
            'id' => $client->id,
            'name' => $client->displayName(),
            'type' => $client->type,
            'status' => $this->statusOf($client),
            'email' => $client->email,
            'phone' => $client->phone,
            'contact_name' => $client->contact_name,
            'projects' => $projects->map(fn (Project $p): array => ['name' => $p->name, 'slug' => $p->slug])->all(),
            'teams' => $client->teams->sortBy('key')->map(fn (Team $t): array => ['key' => $t->key, 'name' => $t->name])->values()->all(),
        ];
    }

    /** "Acme (lead), proyectos: Web; equipos: LAM, JAN." */
    protected function describeLinks(array $presented): string
    {
        $bits = [];
        if ($presented['projects'] !== []) {
            $bits[] = 'proyectos: '.implode(', ', array_column($presented['projects'], 'name'));
        }
        if ($presented['teams'] !== []) {
            $bits[] = 'equipos: '.implode(', ', array_column($presented['teams'], 'key'));
        }

        return $bits === [] ? '' : ' — '.implode('; ', $bits);
    }
}
