<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Modules\Cycles\Models\CycleResource;
use App\Modules\Issues\Models\IssueResource;
use App\Modules\Projects\Models\ProjectResource;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Files attached to issues, projects and sprints. They live on the private
 * disk and are only served here, to members of the owning workspace, as a
 * download: an uploaded .html or .svg must never run on AIMS's origin.
 * Anyone else gets a 404.
 */
final class ResourceFileController
{
    /** @var array<string, class-string<Model>> */
    private const KINDS = [
        'issue' => IssueResource::class,
        'project' => ProjectResource::class,
        'cycle' => CycleResource::class,
    ];

    public function __invoke(Request $request, string $kind, int $resource): StreamedResponse
    {
        $model = self::KINDS[$kind] ?? abort(404);

        /** @var IssueResource|ProjectResource|CycleResource|null $row */
        $row = $model::query()->find($resource);
        abort_if($row === null || $row->type !== 'file', 404);

        $workspaceId = match ($kind) {
            'issue' => $row->issue()->withoutGlobalScopes()->value('workspace_id'),
            'project' => $row->project()->withoutGlobalScopes()->value('workspace_id'),
            'cycle' => $row->cycle?->team?->workspace_id,
        };

        $user = $request->user();
        abort_unless(
            $workspaceId !== null
                && $user->client_id === null
                && WorkspaceMember::query()->where('workspace_id', $workspaceId)->where('user_id', $user->id)->exists(),
            404,
        );

        $media = $row->getFirstMedia('attachment');
        abort_if($media === null, 404);

        $name = (string) ($row->name ?: $media->file_name);
        $extension = pathinfo($media->file_name, PATHINFO_EXTENSION);
        if ($extension !== '' && ! str_ends_with(strtolower($name), '.'.strtolower($extension))) {
            $name .= '.'.$extension;
        }

        return Storage::disk($media->disk)->download($media->getPathRelativeToRoot(), $name, [
            // Forced download, never sniffed, and sandboxed if a browser
            // opens it anyway: no script in an upload runs as AIMS.
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    /**
     * URL the UI links to for a file resource.
     */
    public static function url(string $kind, int $resourceId): string
    {
        return route('resource-files.show', ['kind' => $kind, 'resource' => $resourceId]);
    }
}
