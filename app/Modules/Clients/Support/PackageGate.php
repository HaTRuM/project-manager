<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Issues\Models\Issue;
use Illuminate\Validation\ValidationException;

/**
 * The single place that enforces package dependencies on day-to-day work:
 * a task of an accepted package cannot enter a sprint or be started while
 * a package it depends on is not accepted and done.
 */
final class PackageGate
{
    public static function ensureCanSchedule(Issue $issue, bool $entersSprint, bool $starts, string $errorKey = 'cycle_id'): void
    {
        $reason = self::blockReason($issue, $entersSprint, $starts);
        if ($reason !== null) {
            throw ValidationException::withMessages([$errorKey => $reason]);
        }
    }

    /** Same rule for callers that report errors themselves (MCP tools). */
    public static function blockReason(Issue $issue, bool $entersSprint, bool $starts): ?string
    {
        if (! $entersSprint && ! $starts) {
            return null;
        }

        $blocker = app(DevelopmentPlan::class)->blockerFor($issue);
        if ($blocker === null) {
            return null;
        }

        $why = $blocker->status === 'accepted' ? 'aún no está terminado' : 'el cliente aún no lo ha aceptado';

        return "Tarea bloqueada: su paquete depende de «{$blocker->title}», que {$why}.";
    }
}
