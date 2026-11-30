<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Invariants of offer packages that the database cannot express:
 * tasks come from the client's projects and sit in one live package at a
 * time; dependencies stay within the client and never form a cycle.
 */
final class PackageRules
{
    /** @param list<int> $issueIds */
    public static function ensureIssuesAvailable(OfferPackage $package, array $issueIds): void
    {
        if ($issueIds === []) {
            return;
        }

        $offer = $package->offer;
        $allowed = DB::table('issues')
            ->join('projects', 'projects.id', '=', 'issues.project_id')
            ->whereIn('issues.id', $issueIds)
            ->where('issues.workspace_id', $offer->workspace_id)
            ->where('projects.client_id', $offer->client_id)
            ->whereNull('issues.deleted_at')
            ->pluck('issues.id')
            ->all();

        if (count($allowed) !== count(array_unique($issueIds))) {
            throw ValidationException::withMessages([
                'issue_ids' => 'Solo puedes incluir tareas de los proyectos de este cliente.',
            ]);
        }

        $taken = DB::table('offer_package_issue')
            ->join('offer_packages', 'offer_packages.id', '=', 'offer_package_issue.offer_package_id')
            ->whereIn('offer_package_issue.issue_id', $issueIds)
            ->where('offer_packages.id', '!=', $package->id)
            ->where('offer_packages.status', '!=', OfferPackage::REJECTED)
            ->pluck('offer_packages.title')
            ->unique()
            ->values();

        if ($taken->isNotEmpty()) {
            throw ValidationException::withMessages([
                'issue_ids' => 'Alguna tarea ya está en otro paquete: '.$taken->implode(', ').'.',
            ]);
        }
    }

    /** @param list<int> $dependencyIds */
    public static function ensureValidDependencies(OfferPackage $package, array $dependencyIds): void
    {
        if (in_array($package->id, $dependencyIds, true)) {
            throw ValidationException::withMessages(['package_ids' => 'Un paquete no puede depender de sí mismo.']);
        }
        if ($dependencyIds === []) {
            return;
        }

        $offer = $package->offer;
        $sameClient = OfferPackage::query()
            ->whereIn('id', $dependencyIds)
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()
                ->where('workspace_id', $offer->workspace_id)
                ->where('client_id', $offer->client_id))
            ->count();
        if ($sameClient !== count(array_unique($dependencyIds))) {
            throw ValidationException::withMessages(['package_ids' => 'Solo puede depender de paquetes del mismo cliente.']);
        }

        // Cycle: walking dependencies from any new dependency must never
        // reach this package.
        $seen = [];
        $stack = $dependencyIds;
        while ($stack !== []) {
            $id = array_pop($stack);
            if ($id === $package->id) {
                throw ValidationException::withMessages(['package_ids' => 'Esa dependencia crearía un ciclo entre paquetes.']);
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            foreach (DB::table('offer_package_dependencies')->where('offer_package_id', $id)->pluck('depends_on_package_id') as $next) {
                $stack[] = (int) $next;
            }
        }
    }

    /** Offers can only be edited while they are drafts. */
    public static function ensureDraft(Offer $offer): void
    {
        abort_unless($offer->isDraft(), 409, 'La oferta ya se ha enviado y no se puede modificar.');
    }
}
