<?php

declare(strict_types=1);

namespace App\Modules\Initiatives\Mcp\Tools;

use App\Modules\Initiatives\Models\Initiative;
use App\Modules\Projects\Mcp\Tools\ResolvesProjectRefs;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;

/**
 * Initiative references for the Initiatives MCP tools (slug, exact name or
 * every word of the name), workspace-scoped and never guessed. Projects are
 * resolved with the Projects module's helpers.
 */
trait ResolvesInitiativeRefs
{
    use ResolvesProjectRefs;

    /**
     * @return array{0: ?Initiative, 1: ?string}
     */
    protected function resolveInitiativeRef(Workspace $workspace, ?string $reference): array
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return [null, 'Falta `initiative`: su slug o su nombre.'];
        }

        $initiatives = Initiative::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->orderBy('name')
            ->get();

        $matches = $initiatives->filter(fn (Initiative $i): bool => strcasecmp($i->slug, $reference) === 0);
        if ($matches->isEmpty()) {
            $matches = $initiatives->filter(fn (Initiative $i): bool => $this->normalizeRef($i->name) === $this->normalizeRef($reference));
        }
        if ($matches->isEmpty()) {
            $matches = $initiatives->filter(fn (Initiative $i): bool => $this->matchesAllWords($i->name.' '.$i->slug, $reference));
        }

        if ($matches->count() === 1) {
            return [$matches->first(), null];
        }
        if ($matches->count() > 1) {
            return [null, "Varias iniciativas coinciden con «{$reference}»: ".$this->listInitiatives($matches).'. ¿Cuál? Usa el slug.'];
        }

        return [null, "Ninguna iniciativa coincide con «{$reference}». Usa initiatives-list para ver los nombres."];
    }

    /** @param Collection<int, Initiative> $initiatives */
    protected function listInitiatives(Collection $initiatives): string
    {
        return $initiatives->map(fn (Initiative $i): string => "{$i->name} ({$i->slug})")->implode(', ');
    }

    /** @return array<string, mixed> */
    protected function presentInitiative(Initiative $initiative): array
    {
        $initiative->loadMissing(['owner:id,name,email', 'parent:id,name,slug']);

        return [
            'slug' => $initiative->slug,
            'name' => $initiative->name,
            'description' => $initiative->description,
            'state' => $initiative->state?->value,
            'owner' => $initiative->owner?->email,
            'parent' => $initiative->parent?->slug,
            'color' => $initiative->color,
            'icon' => $initiative->icon,
            'start_date' => $initiative->start_date?->toDateString(),
            'target_date' => $initiative->target_date?->toDateString(),
            'completed_at' => $initiative->completed_at?->toIso8601String(),
            'projects' => $initiative->projects()->orderBy('initiative_projects.sort_order')->get(['projects.name', 'projects.slug'])
                ->map(fn ($p): array => ['name' => $p->name, 'slug' => $p->slug])->values()->all(),
            'url' => '/initiatives/'.$initiative->slug,
        ];
    }
}
