<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Issues\Support\IssueFamily;
use Illuminate\Support\Facades\DB;

/**
 * Which work a package takes in. Putting a historia (or an épica) in a
 * package puts everything below it there too, also tasks added later. When
 * a task ends up under two packages, the closest one wins: its own before
 * its story's.
 */
final class PackageCoverage
{
    /**
     * Issues attached to a live (not rejected) package, other than `$except`.
     *
     * @return array<int, string> issue id => package title
     */
    public static function attachedElsewhere(?int $except, int $clientId): array
    {
        return DB::table('offer_package_issue')
            ->join('offer_packages', 'offer_packages.id', '=', 'offer_package_issue.offer_package_id')
            ->join('offers', 'offers.id', '=', 'offer_packages.offer_id')
            ->where('offers.client_id', $clientId)
            ->where('offer_packages.status', '!=', OfferPackage::REJECTED)
            ->when($except !== null, fn ($q) => $q->where('offer_packages.id', '!=', $except))
            ->pluck('offer_packages.title', 'offer_package_issue.issue_id')
            ->all();
    }

    /**
     * The tasks that tell how far a package is: the ones with nothing below.
     *
     * @return list<int>
     */
    public static function leafIds(OfferPackage $package): array
    {
        $attached = $package->issues()->whereNull('issues.deleted_at')->pluck('issues.id')->map(fn ($id) => (int) $id)->all();
        if ($attached === []) {
            return [];
        }
        $elsewhere = array_keys(self::attachedElsewhere($package->id, (int) DB::table('offers')->where('id', $package->offer_id)->value('client_id')));
        $below = IssueFamily::below($attached, $elsewhere);
        $parents = array_flip(array_values($below));

        return array_values(array_filter(
            array_unique([...$attached, ...array_keys($below)]),
            fn (int $id): bool => ! isset($parents[$id]),
        ));
    }

    /**
     * Live packages this issue belongs to, by itself or through the closest
     * historia or épica above it.
     *
     * @return list<int>
     */
    public static function packageIdsOf(int $issueId): array
    {
        foreach ([$issueId, ...IssueFamily::above($issueId)] as $id) {
            $packages = DB::table('offer_package_issue')
                ->join('offer_packages', 'offer_packages.id', '=', 'offer_package_issue.offer_package_id')
                ->where('offer_package_issue.issue_id', $id)
                ->where('offer_packages.status', '!=', OfferPackage::REJECTED)
                ->pluck('offer_packages.id')->map(fn ($v) => (int) $v)->all();
            if ($packages !== []) {
                return $packages;
            }
        }

        return [];
    }

    /**
     * Other live packages that already have this issue, something below it
     * or something above it.
     *
     * @param  list<int>  $issueIds
     * @return array<int, list<string>> issue id => package titles, only those in conflict
     */
    public static function conflicts(OfferPackage $package, array $issueIds): array
    {
        $elsewhere = self::attachedElsewhere($package->id, (int) $package->offer->client_id);
        if ($elsewhere === []) {
            return [];
        }
        $out = [];
        foreach ($issueIds as $id) {
            $family = [$id, ...array_keys(IssueFamily::below([$id])), ...IssueFamily::above($id)];
            $titles = array_values(array_unique(array_intersect_key($elsewhere, array_flip($family))));
            if ($titles !== []) {
                $out[$id] = $titles;
            }
        }

        return $out;
    }

    /**
     * Drops what is already inside another item of the list: with the whole
     * historia in, its tasks don't need to be listed.
     *
     * @param  list<int>  $issueIds
     * @return list<int>
     */
    public static function compact(array $issueIds): array
    {
        $inside = IssueFamily::below($issueIds);

        return array_values(array_filter(array_unique($issueIds), function (int $id) use ($issueIds, $inside): bool {
            return ! isset($inside[$id]) && array_intersect(IssueFamily::above($id), $issueIds) === [];
        }));
    }
}
