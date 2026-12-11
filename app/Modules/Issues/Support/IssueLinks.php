<?php

declare(strict_types=1);

namespace App\Modules\Issues\Support;

use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Issues\Models\IssueResource;
use Illuminate\Support\Facades\DB;

/**
 * Links left on an issue: where to try it, its designs, its documents.
 * They are for the team; the client only sees what a shared delivery shows.
 */
final class IssueLinks
{
    public const TRY = 'probar';

    public const DESIGN = 'diseno';

    public const DOCUMENT = 'documento';

    public const KINDS = [self::TRY, self::DESIGN, self::DOCUMENT];

    /**
     * Saves a link. The same URL on the same issue is updated instead of
     * repeated, so an agent can leave it again on every round.
     */
    public static function save(Issue $issue, string $name, string $url, ?string $kind, ?int $byId): IssueResource
    {
        return DB::transaction(function () use ($issue, $name, $url, $kind, $byId): IssueResource {
            $existing = IssueResource::query()->where('issue_id', $issue->id)->where('type', 'link')->where('url', $url)->first();
            if ($existing !== null) {
                $existing->update(['name' => $name, 'kind' => $kind ?? $existing->kind]);

                return $existing;
            }

            $resource = IssueResource::create([
                'issue_id' => $issue->id,
                'type' => 'link',
                'kind' => $kind,
                'name' => $name,
                'url' => $url,
                'created_by_user_id' => $byId,
            ]);
            IssueActivity::create([
                'issue_id' => $issue->id,
                'actor_user_id' => $byId,
                'kind' => 'resource_added',
                'payload' => [
                    'resource_id' => $resource->id,
                    'resource_type' => 'link',
                    'resource_name' => $resource->name,
                    'resource_url' => $resource->url,
                ],
                'occurred_at' => now(),
            ]);

            return $resource;
        });
    }

    /** @return list<array{id: int, kind: ?string, name: string, url: string}> newest first */
    public static function of(Issue $issue): array
    {
        return IssueResource::query()->where('issue_id', $issue->id)->where('type', 'link')->latest('id')->get()
            ->map(fn (IssueResource $r): array => ['id' => $r->id, 'kind' => $r->kind, 'name' => $r->name, 'url' => (string) $r->url])
            ->all();
    }
}
