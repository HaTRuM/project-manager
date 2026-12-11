<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\PackageContents;
use App\Modules\Clients\Support\PackageCoverage;
use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

/**
 * Shared by the tools that write offers and their packages: how spoken
 * references to a draft offer, a package, a task or a dependency resolve,
 * and the payload they return. Nothing is guessed: an ambiguous or unknown
 * reference is an error that names the candidates, and nothing is written.
 *
 * OfferPackage has no workspace scope: every lookup goes through an offer
 * already resolved inside the bound workspace.
 */
trait WritesOffers
{
    use SpeaksClientsDomain;

    /**
     * An offer that can still be edited (a draft).
     *
     * @return array{0: ?Offer, 1: ?string}
     */
    protected function resolveDraftOffer(Workspace $workspace, string $reference): array
    {
        [$offer, $error] = $this->resolveOffer($workspace, $reference);
        if ($offer === null) {
            return [null, $error];
        }
        if (! $offer->isDraft()) {
            return [null, "El presupuesto {$offer->number} «{$offer->title}» ya se ha enviado y no se puede modificar."];
        }

        return [$offer, null];
    }

    /**
     * A package of the offer by its position (1-based, as listed) or by its title.
     *
     * @return array{0: ?OfferPackage, 1: ?string}
     */
    protected function resolvePackage(Offer $offer, string $reference): array
    {
        $reference = trim($reference);
        $packages = $offer->packages()->get()->values();
        $listing = $this->listPackages($packages);

        if ($packages->isEmpty()) {
            return [null, "El presupuesto {$offer->number} no tiene paquetes."];
        }

        if (ctype_digit($reference)) {
            $byPosition = $packages->get((int) $reference - 1);

            return $byPosition !== null
                ? [$byPosition, null]
                : [null, "El presupuesto {$offer->number} no tiene un paquete {$reference}. Paquetes: {$listing}."];
        }

        $exact = $packages->filter(fn (OfferPackage $p): bool => $this->normalizeText($p->title) === $this->normalizeText($reference));
        $matches = $exact->isNotEmpty() ? $exact : $packages->filter(fn (OfferPackage $p): bool => $this->matchesWords($p->title, $reference));

        if ($matches->count() === 1) {
            return [$matches->first(), null];
        }
        if ($matches->isEmpty()) {
            return [null, "Ningún paquete de {$offer->number} coincide con «{$reference}». Paquetes: {$listing}."];
        }

        return [null, "Varios paquetes de {$offer->number} coinciden con «{$reference}»: ".$this->listPackages($matches, $packages).'. ¿Cuál? Repite con su número de posición.'];
    }

    /**
     * Packages another one may depend on: any package of the same client
     * (this offer or another). "2" is a position in this offer; prefix the
     * offer number ("2026-001 Exportaciones") to pick from another offer.
     *
     * @param  list<string>  $references
     * @return array{0: list<int>, 1: ?string}
     */
    protected function resolveDependencies(Offer $offer, array $references): array
    {
        $candidates = OfferPackage::query()
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()
                ->where('workspace_id', $offer->workspace_id)
                ->where('client_id', $offer->client_id))
            ->with(['offer' => fn ($q) => $q->withoutGlobalScopes()])
            ->orderBy('offer_id')->orderBy('position')->orderBy('id')
            ->get();

        $ids = [];
        foreach ($references as $reference) {
            $reference = trim($reference);

            if (ctype_digit($reference)) {
                [$package, $error] = $this->resolvePackage($offer, $reference);
                if ($package === null) {
                    return [[], $error];
                }
                $ids[] = $package->id;

                continue;
            }

            $pool = $candidates;
            $title = $reference;
            if (preg_match('/^(\d{4}-\d+)[\s:\/·-]+(.+)$/u', $reference, $m) === 1) {
                $pool = $candidates->filter(fn (OfferPackage $p): bool => $p->offer->number === $m[1]);
                $title = $m[2];
            }

            $exact = $pool->filter(fn (OfferPackage $p): bool => $this->normalizeText($p->title) === $this->normalizeText($title));
            $matches = $exact->isNotEmpty() ? $exact : $pool->filter(fn (OfferPackage $p): bool => $this->matchesWords($p->title, $title));

            if ($matches->isEmpty()) {
                return [[], "Ningún paquete de este cliente coincide con «{$reference}». Solo puede depender de paquetes del mismo cliente."];
            }
            if ($matches->count() > 1) {
                $list = $matches->take(8)->map(fn (OfferPackage $p): string => "«{$p->title}» ({$p->offer->number})")->implode(', ');

                return [[], "Varios paquetes coinciden con «{$reference}»: {$list}. ¿Cuál? Antepón el número del presupuesto, p. ej. \"{$matches->first()->offer->number} {$matches->first()->title}\"."];
            }

            $ids[] = $matches->first()->id;
        }

        return [array_values(array_unique($ids)), null];
    }

    /**
     * Tasks of the client's projects, by identifier (ENG-12) or title words.
     *
     * @param  list<string>  $references
     * @return array{0: list<int>, 1: ?string}
     */
    protected function resolveClientIssues(Offer $offer, array $references): array
    {
        if ($references === []) {
            return [[], null];
        }

        $projectIds = Project::query()->withoutGlobalScopes()
            ->where('workspace_id', $offer->workspace_id)
            ->where('client_id', $offer->client_id)
            ->pluck('id');
        $issues = Issue::query()->withoutGlobalScopes()
            ->where('workspace_id', $offer->workspace_id)
            ->whereIn('project_id', $projectIds)
            ->whereNull('deleted_at')
            ->whereNull('archived_at')
            ->with('team:id,key')
            ->orderBy('id')
            ->get(['id', 'team_id', 'number', 'title']);

        $ids = [];
        foreach ($references as $reference) {
            $reference = trim($reference);

            if (preg_match('/^([A-Za-z]+)\s*-?\s*(\d+)$/', $reference, $m) === 1) {
                $match = $issues->first(fn (Issue $i): bool => strcasecmp((string) $i->team?->key, $m[1]) === 0 && (int) $i->number === (int) $m[2]);
                if ($match !== null) {
                    $ids[] = $match->id;

                    continue;
                }
            }

            $matches = $issues->filter(fn (Issue $i): bool => $this->matchesWords($i->title, $reference));
            if ($matches->count() === 1) {
                $ids[] = $matches->first()->id;

                continue;
            }

            $client = $offer->client()->withoutGlobalScopes()->first()?->displayName() ?? 'el cliente';
            if ($matches->isEmpty()) {
                return [[], "Ninguna tarea de los proyectos de {$client} coincide con «{$reference}». Solo entran tareas de sus proyectos; usa el identificador (p. ej. ENG-12)."];
            }

            $list = $matches->take(8)->map(fn (Issue $i): string => $this->issueKey($i)." «{$i->title}»")->implode(', ');

            return [[], "Varias tareas coinciden con «{$reference}»: {$list}. ¿Cuál? Repite con su identificador."];
        }

        return [array_values(array_unique($ids)), null];
    }

    protected function validationError(ValidationException $e): Response
    {
        return Response::error((string) collect($e->errors())->flatten()->first());
    }

    /** @return array<string, mixed> */
    protected function presentOffer(Offer $offer): array
    {
        $offer = $offer->fresh();
        $offer->load([
            'client' => fn ($q) => $q->withoutGlobalScopes(),
            'project' => fn ($q) => $q->withoutGlobalScopes(),
            'packages.issues.team',
            'packages.dependencies.offer' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        $contents = new PackageContents($offer);
        $subtotal = (int) $offer->packages->sum('price_cents');
        $vat = (int) $offer->packages->sum(fn (OfferPackage $p) => $p->vatCents($offer->vat_rate));

        return [
            'id' => $offer->id,
            'number' => $offer->number,
            'title' => $offer->title,
            'client' => $offer->client?->displayName(),
            'project' => $offer->project?->name,
            'status' => $this->offerStatus($offer),
            'intro' => $offer->intro,
            'vat_rate' => $offer->vat_rate,
            'valid_until' => $offer->valid_until?->toDateString(),
            'packages' => $offer->packages->values()->map(fn (OfferPackage $p, int $i): array => [
                'position' => $i + 1,
                'id' => $p->id,
                'title' => $p->title,
                'description' => $p->description,
                'price_cents' => $p->price_cents,
                'lead_time_days' => $p->lead_time_days,
                'status' => $p->status,
                'depends_on' => $p->dependencies->map(fn (OfferPackage $d): string => $d->offer_id === $offer->id
                    ? $d->title
                    : "{$d->offer->number} {$d->title}")->values()->all(),
                'issues' => $p->issues->whereNull('deleted_at')->map(fn (Issue $i): string => $this->issueKey($i))->values()->all(),
                // How the client reads it.
                'stories' => array_map(fn (array $s): array => [
                    'identifier' => $s['identifier'],
                    'title' => $s['title'],
                    'client_summary' => $s['summary'],
                    'whole' => $s['whole'],
                    'tasks' => count($s['tasks']),
                    'tasks_in_story' => $s['of'],
                ], $contents->forTeam($p)['stories']),
                'task_count' => count(PackageCoverage::leafIds($p)),
            ])->all(),
            'totals' => ['subtotal_cents' => $subtotal, 'vat_cents' => $vat, 'total_cents' => $subtotal + $vat],
            'url' => '/offers/'.$offer->id,
        ];
    }

    /** @param array<string, mixed> $package One entry of presentOffer()['packages']. */
    protected function describePackage(array $package): string
    {
        $bits = [$this->euros($package['price_cents'])];
        if ($package['lead_time_days']) {
            $bits[] = "{$package['lead_time_days']} días";
        }
        $stories = count($package['stories']);
        if ($stories > 0) {
            $bits[] = $stories === 1 ? '1 historia' : "{$stories} historias";
        }
        $n = $package['task_count'];
        $bits[] = $n === 1 ? '1 tarea' : "{$n} tareas";
        if ($package['depends_on'] !== []) {
            $bits[] = 'depende de '.implode(', ', $package['depends_on']);
        }

        return "«{$package['title']}» (".implode(', ', $bits).')';
    }

    protected function issueKey(Issue $issue): string
    {
        return ($issue->team?->key ?? 'ISSUE').'-'.$issue->number;
    }

    /**
     * "1. Exportaciones, 2. Citas online" — positions taken from `$all`.
     *
     * @param  Collection<int, OfferPackage>  $packages
     * @param  Collection<int, OfferPackage>|null  $all
     */
    private function listPackages(Collection $packages, ?Collection $all = null): string
    {
        $all = ($all ?? $packages)->values();

        return $packages->map(fn (OfferPackage $p): string => ($all->search(fn (OfferPackage $q) => $q->id === $p->id) + 1).". {$p->title}")->implode(', ');
    }
}
