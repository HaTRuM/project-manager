<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Modules\Clients\Models\Client;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\WorkTree;
use App\Modules\Projects\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Explicit, scope-independent queries for the portal: everything is
 * constrained by the client's workspace and project ids.
 */
final class PortalScope
{
    public static function client(): Client
    {
        return app('portal.client');
    }

    /** The contact the portal is shown to; 0 in a preview of a client without contacts. */
    public static function viewerId(): int
    {
        return (int) app('portal.viewer_id');
    }

    /** @return Builder<Project> */
    public static function projects(): Builder
    {
        $c = self::client();

        return Project::query()->withoutGlobalScopes()
            ->where('workspace_id', $c->workspace_id)
            ->where('client_id', $c->id)
            ->whereNull('deleted_at');
    }

    /** @return Builder<Issue> never variants nor ideas nobody accepted */
    public static function issues(): Builder
    {
        return WorkTree::presentable(Issue::query()->withoutGlobalScopes())
            ->where('issues.workspace_id', self::client()->workspace_id)
            ->whereIn('issues.project_id', self::projects()->select('id'));
    }

    /** The client's work, structured. */
    public static function tree(?int $projectId = null): WorkTree
    {
        return new WorkTree(self::issues()
            ->when($projectId !== null, fn ($q) => $q->where('issues.project_id', $projectId))
            ->with(WorkTree::relations())
            ->orderBy('sort_order')->orderBy('number')->get());
    }

    public static function issueByIdentifier(string $identifier): Issue
    {
        if (preg_match('/^([A-Za-z]+)-(\d+)$/', $identifier, $m) !== 1) {
            throw new NotFoundHttpException;
        }

        $issue = self::issues()
            ->whereHas('team', fn ($q) => $q->withoutGlobalScopes()->where('key', strtoupper($m[1])))
            ->where('number', (int) $m[2])
            ->first();

        return $issue ?? throw new NotFoundHttpException;
    }
}
