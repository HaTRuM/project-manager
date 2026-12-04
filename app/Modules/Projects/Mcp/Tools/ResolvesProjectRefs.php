<?php

declare(strict_types=1);

namespace App\Modules\Projects\Mcp\Tools;

use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Human references for the Projects (and Initiatives) MCP tools. Every
 * lookup is scoped to the bound workspace, and nothing is ever guessed:
 * several matches come back as an error listing them.
 */
trait ResolvesProjectRefs
{
    /**
     * A project by slug, by exact name, or by every word of its name.
     * `$trashed` looks only in the trash (restore / delete forever).
     *
     * @return array{0: ?Project, 1: ?string, 2: bool} [project, Spanish error, matched by loose words]
     */
    protected function resolveProjectRef(Workspace $workspace, ?string $reference, bool $trashed = false): array
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return [null, 'Falta `project`: su slug o su nombre.', false];
        }

        $query = Project::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id);
        $trashed ? $query->whereNotNull('deleted_at') : $query->whereNull('deleted_at');
        $projects = $query->orderBy('name')->get();

        $exact = $projects->filter(fn (Project $p): bool => strcasecmp($p->slug, $reference) === 0);
        if ($exact->isEmpty()) {
            $exact = $projects->filter(fn (Project $p): bool => $this->normalizeRef($p->name) === $this->normalizeRef($reference));
        }
        if ($exact->count() === 1) {
            return [$exact->first(), null, false];
        }
        if ($exact->count() > 1) {
            return [null, 'Varios proyectos se llaman así: '.$this->listProjects($exact).'. Usa el slug.', false];
        }

        $candidates = $projects->filter(fn (Project $p): bool => $this->matchesAllWords($p->name.' '.$p->slug, $reference));
        if ($candidates->count() === 1) {
            return [$candidates->first(), null, true];
        }
        if ($candidates->count() > 1) {
            return [null, "Varios proyectos coinciden con «{$reference}»: ".$this->listProjects($candidates).'. ¿Cuál? Usa el slug.', false];
        }

        $where = $trashed ? 'en la papelera' : 'activo';
        $hint = $trashed ? '' : ' Usa projects-list para ver los nombres.';

        return [null, "Ningún proyecto {$where} coincide con «{$reference}».{$hint}", false];
    }

    /** @param Collection<int, Project> $projects */
    protected function listProjects(Collection $projects): string
    {
        return $projects->map(fn (Project $p): string => "{$p->name} ({$p->slug})")->implode(', ');
    }

    protected function normalizeRef(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', Str::lower(Str::ascii($text))));
    }

    /** Every word of the reference appears in the haystack (accents and case ignored). */
    protected function matchesAllWords(string $haystack, string $reference): bool
    {
        $words = array_filter(preg_split('/[^a-z0-9]+/', $this->normalizeRef($reference)) ?: [], fn (string $w): bool => $w !== '');
        if ($words === []) {
            return false;
        }
        $haystack = $this->normalizeRef($haystack);
        foreach ($words as $word) {
            if (! str_contains($haystack, $word)) {
                return false;
            }
        }

        return true;
    }

    /** Treats "" as null, for clearable fields. */
    protected function blankToNull(mixed $value): mixed
    {
        return is_string($value) && trim($value) === '' ? null : $value;
    }

    protected function confirmed(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'true'], true);
    }
}
