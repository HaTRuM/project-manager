<?php

declare(strict_types=1);

namespace App\Modules\Cycles\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Cycles\Models\CycleResource;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'List, add or remove the LINKS attached to a cycle (a sprint) — the "Recursos" box of the sprint '
    .'page (specs, dashboards, recordings…). `action`: "list", "add" (needs `name` and an http/https '
    .'`url`) or "remove" (pick the link by `resource` = its name, url or id from "list"). Files are '
    .'uploaded and removed on the web only. Address the sprint with `team_key` (optional with one team) '
    .'and `cycle` (number or "current").'
)]
class CyclesResources extends Tool
{
    use ResolvesCycleRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'action' => 'required|in:list,add,remove',
            'team_key' => 'nullable|string|max:16',
            'cycle' => 'nullable',
            'name' => 'required_if:action,add|nullable|string|max:200',
            'url' => 'required_if:action,add|nullable|url:http,https|max:1024',
            'resource' => 'required_if:action,remove|nullable|string|max:1024',
        ], [
            'url.url' => 'La url debe ser un enlace http o https.',
        ])->validate();

        [$team, $error] = $this->resolveCycleTeam($workspace, $data['team_key'] ?? null);
        if ($team === null) {
            return Response::error((string) $error);
        }
        [$cycle, $error] = $this->resolveCycleRef($team, $data['cycle'] ?? null);
        if ($cycle === null) {
            return Response::error((string) $error);
        }
        $where = "{$team->key} sprint {$cycle->number}";

        if ($data['action'] === 'add') {
            $resource = DB::transaction(fn () => CycleResource::create([
                'cycle_id' => $cycle->id,
                'type' => 'link',
                'name' => $data['name'],
                'url' => $data['url'],
                'created_by_user_id' => auth()->id(),
            ]));

            return $this->respond($cycle, "Enlace «{$resource->name}» añadido a {$where}.");
        }

        if ($data['action'] === 'remove') {
            $ref = trim((string) $data['resource']);
            $all = CycleResource::query()->where('cycle_id', $cycle->id)->orderBy('id')->get();
            $matches = $all->filter(fn (CycleResource $r): bool => (is_numeric($ref) && (int) $ref === $r->id)
                || mb_strtolower($r->name) === mb_strtolower($ref)
                || ($r->url !== null && $r->url === $ref));

            if ($matches->isEmpty()) {
                return Response::error("No hay ningún recurso «{$ref}» en {$where}. Recursos: "
                    .($all->map(fn (CycleResource $r): string => "#{$r->id} {$r->name}")->implode(', ') ?: '(ninguno)').'.');
            }
            if ($matches->count() > 1) {
                return Response::error("Varios recursos coinciden con «{$ref}»: "
                    .$matches->map(fn (CycleResource $r): string => "#{$r->id} {$r->name} ({$r->url})")->implode(', ')
                    .'. Repite con resource = el id. No se ha quitado nada.');
            }

            $resource = $matches->first();
            if ($resource->type !== 'link') {
                return Response::error("«{$resource->name}» es un archivo: los archivos se quitan desde la web. No se ha quitado nada.");
            }

            DB::transaction(fn () => $resource->delete());

            return $this->respond($cycle, "Enlace «{$resource->name}» ({$resource->url}) quitado de {$where}.");
        }

        return $this->respond($cycle, null);
    }

    private function respond(Cycle $cycle, ?string $summary): Response
    {
        $resources = CycleResource::query()->where('cycle_id', $cycle->id)->orderBy('id')->get()
            ->map(fn (CycleResource $r): array => ['id' => $r->id, 'type' => $r->type, 'name' => $r->name, 'url' => $r->url])
            ->all();

        return Response::json([
            'summary' => $summary ?? count($resources).' recurso(s) en el sprint.',
            'resources' => $resources,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'add', 'remove'])->required()->description('"list", "add" or "remove".'),
            'team_key' => $schema->string()->description('Team key (e.g. "ENG"). Optional when the workspace has a single team.'),
            'cycle' => $schema->string()->description('Sprint number within the team (e.g. "3") or "current". Defaults to "current".'),
            'name' => $schema->string()->description('add: link title shown on the sprint page.'),
            'url' => $schema->string()->description('add: http(s) URL.'),
            'resource' => $schema->string()->description('remove: the link\'s name, url or id (from "list").'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
