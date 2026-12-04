<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Issues\Models\IssueResource;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'List, add or remove the LINKS attached to an issue — the "Recursos" box of the issue page '
    .'(designs, PRs, docs, recordings…). `action`: "list", "add" (needs `name` and an http/https '
    .'`url`) or "remove" (pick the link by `resource` = its name, url or id from "list"). Files are '
    .'uploaded and removed on the web only. Find the issue by `identifier` (LAM-275); `query` '
    .'(title words) only works for "list" and "add".'
)]
class IssuesResources extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'action' => 'required|in:list,add,remove',
            'identifier' => 'nullable|string|max:255|required_without:query',
            'query' => 'nullable|string|max:255',
            'name' => 'required_if:action,add|nullable|string|max:200',
            'url' => 'required_if:action,add|nullable|url:http,https|max:1024',
            'resource' => 'required_if:action,remove|nullable|string|max:1024',
        ], [
            'url.url' => 'La url debe ser un enlace http o https.',
        ])->validate();

        [$issue, $error, $byTitle] = $this->resolveIssueRef($workspace, $data['identifier'] ?? null, $data['query'] ?? null);
        if ($issue === null) {
            return Response::error((string) $error);
        }
        $identifier = $this->issueIdentifier($issue);

        if ($data['action'] === 'add') {
            $resource = DB::transaction(function () use ($issue, $data): IssueResource {
                $resource = IssueResource::create([
                    'issue_id' => $issue->id,
                    'type' => 'link',
                    'name' => $data['name'],
                    'url' => $data['url'],
                    'created_by_user_id' => auth()->id(),
                ]);
                // Same activity entry as the web (IssueResourceController::store).
                IssueActivity::create([
                    'issue_id' => $issue->id,
                    'actor_user_id' => auth()->id(),
                    'kind' => 'resource_added',
                    'payload' => [
                        'resource_id' => $resource->id,
                        'resource_type' => 'link',
                        'resource_name' => $resource->name,
                        'resource_url' => $resource->url,
                    ],
                    'occurred_at' => now(),
                ]);

                return $resource;
            });

            return $this->respond($issue, "Enlace «{$resource->name}» añadido a {$identifier} «{$issue->title}».");
        }

        if ($data['action'] === 'remove') {
            if ($byTitle) {
                return Response::error("No se ha quitado nada. La tarea encontrada es {$identifier} «{$issue->title}»: "
                    ."repite con identifier: \"{$identifier}\".");
            }

            $ref = trim((string) $data['resource']);
            $all = IssueResource::query()->where('issue_id', $issue->id)->orderBy('id')->get();
            $matches = $all->filter(fn (IssueResource $r): bool => (is_numeric($ref) && (int) $ref === $r->id)
                || mb_strtolower($r->name) === mb_strtolower($ref)
                || ($r->url !== null && $r->url === $ref));

            if ($matches->isEmpty()) {
                return Response::error("{$identifier} no tiene ningún recurso «{$ref}». Recursos: "
                    .($all->map(fn (IssueResource $r): string => "#{$r->id} {$r->name}")->implode(', ') ?: '(ninguno)').'.');
            }
            if ($matches->count() > 1) {
                return Response::error("Varios recursos coinciden con «{$ref}»: "
                    .$matches->map(fn (IssueResource $r): string => "#{$r->id} {$r->name} ({$r->url})")->implode(', ')
                    .'. Repite con resource = el id. No se ha quitado nada.');
            }

            $resource = $matches->first();
            if ($resource->type !== 'link') {
                return Response::error("«{$resource->name}» es un archivo: los archivos se quitan desde la web. No se ha quitado nada.");
            }

            DB::transaction(function () use ($issue, $resource): void {
                $resource->delete();
                IssueActivity::create([
                    'issue_id' => $issue->id,
                    'actor_user_id' => auth()->id(),
                    'kind' => 'resource_removed',
                    'payload' => ['resource_type' => $resource->type, 'resource_name' => $resource->name],
                    'occurred_at' => now(),
                ]);
            });

            return $this->respond($issue, "Enlace «{$resource->name}» ({$resource->url}) quitado de {$identifier}.");
        }

        return $this->respond($issue, null);
    }

    private function respond(Issue $issue, ?string $summary): Response
    {
        $resources = IssueResource::query()->where('issue_id', $issue->id)->orderBy('id')->get()
            ->map(fn (IssueResource $r): array => ['id' => $r->id, 'type' => $r->type, 'name' => $r->name, 'url' => $r->url])
            ->all();

        return Response::json([
            'summary' => $summary ?? $this->issueIdentifier($issue).' tiene '.count($resources).' recurso(s).',
            'identifier' => $this->issueIdentifier($issue),
            'resources' => $resources,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'add', 'remove'])->required()->description('"list", "add" or "remove".'),
            'identifier' => $schema->string()->description('Issue id (e.g. "LAM-275"). Required to remove.'),
            'query' => $schema->string()->description('Words from the issue title (list/add only); several matches return a list to choose from.'),
            'name' => $schema->string()->description('add: link title shown on the issue.'),
            'url' => $schema->string()->description('add: http(s) URL.'),
            'resource' => $schema->string()->description('remove: the link\'s name, url or id (from "list").'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
