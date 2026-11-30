<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\Offer;
use App\Modules\Workspaces\Models\Workspace;

/** Offer numbers per workspace and year: 2026-001, 2026-002… */
final class OfferNumberer
{
    /** Call inside a transaction: the lock serialises concurrent drafts. */
    public static function next(Workspace $workspace): string
    {
        $year = now()->year;

        $last = Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $workspace->id)
            ->where('number', 'like', $year.'-%')
            ->lockForUpdate()
            ->orderByDesc('number')
            ->value('number');

        $seq = $last === null ? 1 : ((int) substr((string) $last, 5)) + 1;

        return sprintf('%d-%03d', $year, $seq);
    }
}
