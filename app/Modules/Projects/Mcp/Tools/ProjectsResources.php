<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Projects\Models\Project;
use App\Modules\Projects\Models\ProjectActivity;
use App\Modules\Projects\Models\ProjectResource;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Add or remove a resource (a saved link) on a project. action="add" needs `name` and an http/https '
    .'`url` (files cannot be uploaded over MCP; the web does that). action="remove" needs `resource`: its '
    .'name or id (several matches are an error that lists them). Removing is permanent (an uploaded file is '
    .'erased too), so a remove without `confirm: true` removes NOTHING and says what would go — read it '
    .'back to the user and repeat with the resource id and confirm: true. A resource found only by loose '
    .'words is never removed in that same call. Returns the project resources after the change.'
)]
class ProjectsResources extends Tool
{
    use ResolvesProjectRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        [$project, $error] = $this->resolveProjectRef($workspace, $request->get('project'));
        if ($project === null) {
            return Response::error((string) $error);
        }

        return match ($request->get('action')) {
            'add' => $this->add($request, $project),
            'remove' => $this->remove($request, $project),
            default => Response::error('`action` debe ser "add" o "remove".'),
        };
    }

    private function add(Request $request, Project $project): Response
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:200',
            'url' => 'required|url:http,https|max:1024',
        ], [
            'name.required' => 'Falta `name`: el título del enlace.',
            'url.required' => 'Falta `url`.',
            'url.url' => 'La url debe empezar por http:// o https://.',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        $resource = DB::transaction(function () use ($project, $data): ProjectResource {
            $resource = ProjectResource::create([
                'project_id' => $project->id,
                'type' => 'link',
                'name' => $data['name'],
                'url' => $data['url'],
                'created_by_user_id' => auth()->id(),
            ]);

            ProjectActivity::create([
                'project_id' => $project->id,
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

        return Response::json([
            'summary' => "Enlace «{$resource->name}» añadido a «{$project->name}».",
            'project_slug' => $project->slug,
            'resources' => $this->present($project),
        ]);
    }

    private function remove(Request $request, Project $project): Response
    {
        $reference = trim((string) $request->get('resource', ''));
        if ($reference === '') {
            return Response::error('Falta `resource`: el nombre o id del recurso a quitar.');
        }

        $resources = ProjectResource::query()->where('project_id', $project->id)->orderBy('id')->get();
        $matches = ctype_digit($reference)
            ? $resources->where('id', (int) $reference)
            : collect();
        if ($matches->isEmpty()) {
            $matches = $resources->filter(fn (ProjectResource $r): bool => $this->normalizeRef($r->name) === $this->normalizeRef($reference));
        }
        $loose = false;
        if ($matches->isEmpty()) {
            $matches = $resources->filter(fn (ProjectResource $r): bool => $this->matchesAllWords($r->name, $reference));
            $loose = true;
        }

        $describe = fn (ProjectResource $r): string => "«{$r->name}» (id {$r->id}, ".($r->type === 'file' ? 'archivo' : 'enlace').')';
        if ($matches->count() > 1) {
            return Response::error("Varios recursos de «{$project->name}» coinciden con «{$reference}»: ".$matches->map($describe)->implode(', ').'. Usa el id.');
        }
        $resource = $matches->first();
        if ($resource === null) {
            $all = $resources->map($describe)->implode(', ');

            return Response::error("Ningún recurso de «{$project->name}» coincide con «{$reference}». Recursos: ".($all !== '' ? $all : 'ninguno').'.');
        }

        if ($loose || ! $this->confirmed($request->get('confirm'))) {
            return Response::error(
                "No se ha quitado nada. Se eliminaría para siempre el recurso {$describe($resource)} de «{$project->name}». "
                ."Confírmalo con el usuario y repite con resource: \"{$resource->id}\" y confirm: true."
            );
        }

        $name = $resource->name;
        $type = $resource->type;

        DB::transaction(function () use ($project, $resource, $name, $type): void {
            $resource->delete();

            ProjectActivity::create([
                'project_id' => $project->id,
                'actor_user_id' => auth()->id(),
                'kind' => 'resource_removed',
                'payload' => [
                    'resource_type' => $type,
                    'resource_name' => $name,
                ],
                'occurred_at' => now(),
            ]);
        });

        return Response::json([
            'summary' => "Recurso «{$name}» quitado de «{$project->name}».",
            'project_slug' => $project->slug,
            'resources' => $this->present($project),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function present(Project $project): array
    {
        return ProjectResource::query()->where('project_id', $project->id)->orderBy('id')->get()
            ->map(fn (ProjectResource $r): array => ['id' => $r->id, 'type' => $r->type, 'name' => $r->name, 'url' => $r->url])
            ->values()->all();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug or name.')->required(),
            'action' => $schema->string()->enum(['add', 'remove'])->required(),
            'name' => $schema->string()->description('add: title of the link.'),
            'url' => $schema->string()->description('add: http(s) URL.'),
            'resource' => $schema->string()->description('remove: name or id of the resource.'),
            'confirm' => $schema->boolean()->description('remove: true only after the user confirmed what a first call without it read back.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
