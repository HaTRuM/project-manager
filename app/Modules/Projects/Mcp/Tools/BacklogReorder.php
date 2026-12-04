<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Reorder the product backlog of a project (its open issues, the order the team pulls work in). '
    .'`order` lists issue identifiers (e.g. ["EQ-4", "EQ-2"]); they move to the top of the backlog in that '
    .'order (or to the bottom with at="bottom") and every other open issue keeps its relative order. '
    .'"Put EQ-4 first" is order=["EQ-4"]; a full list sets the whole order. Every identifier must be an '
    .'open issue of that project, otherwise nothing changes and the error says which one. The web groups '
    .'épicas (issues with children) apart from loose tasks, so "first" means first within its group there. '
    .'Returns the new backlog order.'
)]
class BacklogReorder extends Tool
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

        $order = $request->get('order');
        if (is_string($order)) {
            $order = preg_split('/[\s,]+/', trim($order)) ?: [];
        }
        if (! is_array($order) || array_filter($order, 'is_string') === []) {
            return Response::error('Falta `order`: una lista de identificadores, p. ej. ["EQ-4", "EQ-2"].');
        }
        $at = $request->get('at') ?? 'top';
        if (! in_array($at, ['top', 'bottom'], true)) {
            return Response::error('`at` debe ser "top" o "bottom".');
        }

        // The same set and order the web backlog shows.
        $backlog = Issue::query()
            ->where('workspace_id', $workspace->id)
            ->where('project_id', $project->id)
            ->whereNull('archived_at')
            ->whereHas('workflowState', fn ($q) => $q->whereNotIn('type', ['completed', 'canceled']))
            ->with('team:id,key')
            ->orderBy('sort_order')
            ->orderBy('number')
            ->get()
            ->keyBy(fn (Issue $i): string => $i->team !== null ? "{$i->team->key}-{$i->number}" : $i->identifier());

        $moved = [];
        foreach ($order as $raw) {
            $identifier = $this->normalizeIdentifier((string) $raw);
            if (! $backlog->has($identifier)) {
                return Response::error(
                    "«{$raw}» no es una tarea abierta del backlog de «{$project->name}». No se ha cambiado nada. "
                    .'Backlog: '.($backlog->isEmpty() ? 'vacío' : $backlog->keys()->implode(', ')).'.'
                );
            }
            if (in_array($identifier, $moved, true)) {
                return Response::error("{$identifier} aparece dos veces en `order`. No se ha cambiado nada.");
            }
            $moved[] = $identifier;
        }

        $rest = $backlog->keys()->reject(fn (string $id): bool => in_array($id, $moved, true))->values()->all();
        $final = $at === 'top' ? [...$moved, ...$rest] : [...$rest, ...$moved];

        DB::transaction(function () use ($final, $backlog): void {
            foreach ($final as $pos => $identifier) {
                Issue::query()->whereKey($backlog[$identifier]->id)->update(['sort_order' => ($pos + 1) * 1000]);
            }
        });

        $where = $at === 'top' ? 'arriba' : 'abajo';

        return Response::json([
            'summary' => 'Backlog de «'.$project->name.'» reordenado: '.implode(', ', $moved)." {$where}.",
            'project_slug' => $project->slug,
            'backlog' => array_map(fn (string $id): array => ['identifier' => $id, 'title' => $backlog[$id]->title], $final),
        ]);
    }

    /** "eq 4", "eq4", "EQ-4" → "EQ-4". */
    private function normalizeIdentifier(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^([A-Za-z]+)\s*-?\s*(\d+)$/', $raw, $m) === 1) {
            return strtoupper($m[1]).'-'.(int) $m[2];
        }

        return strtoupper($raw);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project slug or name.')->required(),
            'order' => $schema->array()->items($schema->string())->description('Issue identifiers in the wanted order, e.g. ["EQ-4", "EQ-2"].')->required(),
            'at' => $schema->string()->enum(['top', 'bottom'])->description('Where the listed issues go; default top.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
