<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Issues\Support\IssueFamily;
use App\Modules\Workspaces\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Writes on offers, their packages and the development plan, shared by the
 * web controllers and the MCP tools so both follow the same rules. Callers
 * check the role and that the offer is still a draft; PackageRules
 * violations surface as ValidationException.
 */
final class OfferEditor
{
    /** @return array<string, mixed> */
    public static function createRules(Workspace $ws, int $clientId): array
    {
        return [
            'client_id' => ['required', 'integer', Rule::exists('clients', 'id')->where('workspace_id', $ws->id)],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('workspace_id', $ws->id)->where('client_id', $clientId)],
            'title' => ['required', 'string', 'max:200'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'vat_rate' => ['nullable', 'integer', 'min:0', 'max:100'],
            'valid_until' => ['nullable', 'date'],
        ];
    }

    /** @return array<string, mixed> */
    public static function updateRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'intro' => ['nullable', 'string', 'max:20000'],
            'vat_rate' => ['required', 'integer', 'min:0', 'max:100'],
            'valid_until' => ['nullable', 'date'],
        ];
    }

    /** @return array<string, mixed> */
    public static function packageRules(): array
    {
        return [
            'title' => ['required', 'string', 'max:200'],
            'description' => ['nullable', 'string', 'max:20000'],
            'price' => ['required'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ];
    }

    /** @return array<string, string> */
    public static function attributeNames(): array
    {
        return [
            'client_id' => 'cliente', 'project_id' => 'proyecto', 'title' => 'título', 'vat_rate' => 'IVA',
            'valid_until' => 'validez', 'price' => 'precio', 'lead_time_days' => 'plazo',
        ];
    }

    /** @param array<string, mixed> $data Validated against createRules(). */
    public function create(Workspace $ws, array $data, ?int $userId): Offer
    {
        return DB::transaction(fn () => Offer::query()->create([
            'workspace_id' => $ws->id,
            'number' => OfferNumberer::next($ws),
            'vat_rate' => $data['vat_rate'] ?? 21,
            'created_by_user_id' => $userId,
        ] + collect($data)->except('vat_rate')->all()));
    }

    /**
     * Validated package input → columns. The price is euros as typed in Spain.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function packageAttributes(array $data): array
    {
        $cents = Money::parseEuros($data['price']);
        if ($cents === null) {
            throw ValidationException::withMessages(['price' => 'Escribe el precio en euros, por ejemplo 1.250,00.']);
        }

        return [
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'price_cents' => $cents,
            'lead_time_days' => $data['lead_time_days'] ?? null,
        ];
    }

    /** @param array<string, mixed> $attributes From packageAttributes(). */
    public function addPackage(Offer $offer, array $attributes): OfferPackage
    {
        return $offer->packages()->create($attributes + [
            'position' => (int) $offer->packages()->max('position') + 1,
        ]);
    }

    /** @param list<int> $issueIds The package's whole task list. */
    public function setIssues(OfferPackage $package, array $issueIds): void
    {
        // Only what comes in: moving tasks between historias may leave an overlap
        // with another package, and that must not block editing this one.
        $now = $package->issues()->pluck('issues.id')->map(fn ($v) => (int) $v)->all();
        PackageRules::ensureIssuesAvailable($package, array_values(array_diff($issueIds, $now)));
        $package->issues()->sync(PackageCoverage::compact($issueIds));
    }

    /**
     * Adds tasks to the ones the package already has, and takes some out.
     *
     * @param  list<int>  $add
     * @param  list<int>  $remove
     */
    public function changeIssues(OfferPackage $package, array $add, array $remove): void
    {
        PackageRules::ensureIssuesAvailable($package, $add);
        $now = $package->issues()->pluck('issues.id')->map(fn ($v) => (int) $v)->all();
        $inside = IssueFamily::below(array_diff($now, $remove));
        if (array_diff(array_intersect($remove, array_keys($inside)), $now) !== []) {
            throw ValidationException::withMessages([
                'issue_ids' => 'Alguna de esas tareas está en el paquete porque su historia está entera. Quita la historia y añade solo las tareas que quieras.',
            ]);
        }
        $package->issues()->sync(PackageCoverage::compact(array_values(array_diff([...$now, ...$add], $remove))));
    }

    /** @param list<int> $packageIds The packages it depends on (whole list). */
    public function setDependencies(OfferPackage $package, array $packageIds): void
    {
        PackageRules::ensureValidDependencies($package, $packageIds);
        $package->dependencies()->sync($packageIds);
    }

    /**
     * Adds the sprint's tasks that belong to the offer's client and are not
     * in another live package. Returns how many were added (or kept).
     */
    public function addSprintIssues(OfferPackage $package, Cycle $cycle): int
    {
        $offer = $package->offer;

        $ids = DB::table('issues')
            ->join('projects', 'projects.id', '=', 'issues.project_id')
            ->where('issues.cycle_id', $cycle->id)
            ->where('projects.client_id', $offer->client_id)
            ->whereNull('issues.deleted_at')
            ->pluck('issues.id')->map(fn ($v) => (int) $v)->all();

        $ids = array_values(array_diff($ids, array_keys(PackageCoverage::conflicts($package, $ids))));
        $now = $package->issues()->pluck('issues.id')->map(fn ($v) => (int) $v)->all();
        $package->issues()->sync(PackageCoverage::compact(array_values(array_unique([...$now, ...$ids]))));

        return count($ids);
    }

    /**
     * The team's development order: package ids in the wanted order.
     * Ids outside the workspace are ignored.
     *
     * @param  list<int>  $packageIds
     */
    public function reorderPlan(Workspace $ws, array $packageIds): void
    {
        $owned = OfferPackage::query()->whereIn('id', $packageIds)
            ->whereHas('offer', fn ($q) => $q->withoutGlobalScopes()->where('workspace_id', $ws->id))
            ->pluck('id')->all();

        DB::transaction(function () use ($packageIds, $owned): void {
            foreach ($packageIds as $i => $id) {
                if (in_array($id, $owned, true)) {
                    OfferPackage::query()->whereKey($id)->update(['dev_priority' => $i + 1]);
                }
            }
        });
    }
}
