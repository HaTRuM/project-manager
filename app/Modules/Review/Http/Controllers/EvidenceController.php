<?php

declare(strict_types=1);

namespace App\Modules\Review\Http\Controllers;

use App\Modules\Issues\Models\Issue;
use App\Modules\Projects\Models\Project;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Support\EvidenceMedia;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Upload (bearer token, for agents and scripts) and inline viewing of the
 * mockups and videos of a delivery. Viewing answers Range requests (206),
 * which Safari on iPad needs to play video.
 */
final class EvidenceController
{
    public function upload(Request $request, int $delivery): JsonResponse
    {
        $d = Delivery::query()->with('issue')->find($delivery);
        abort_if($d === null || ! $this->isMember($request, $d->issue), 404);

        $request->validate([
            'file' => ['required', 'file', 'max:'.(EvidenceMedia::MAX_MB * 1024)],
            'caption' => ['nullable', 'string', 'max:200'],
        ]);
        $media = EvidenceMedia::attach($d, $request->file('file'), $request->input('caption'));

        return response()->json([
            'id' => $media->id,
            'url' => route('review.media', ['media' => $media->id]),
            'summary' => 'Fichero añadido a la entrega.',
        ], 201);
    }

    public function show(Request $request, int $media): BinaryFileResponse
    {
        $m = Media::query()->where('model_type', (new Delivery)->getMorphClass())->find($media);
        $d = $m ? Delivery::query()->with('issue')->find($m->model_id) : null;
        abort_if($d === null || $d->issue === null, 404);
        abort_unless($this->isMember($request, $d->issue) || $this->isClientOf($request, $d), 404);

        $path = Storage::disk($m->disk)->path($m->getPathRelativeToRoot());
        $mime = EvidenceMedia::sniff($path);
        abort_if($mime === null, 404);

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    private function isMember(Request $request, ?Issue $issue): bool
    {
        $user = $request->user();

        return $issue !== null && $user !== null && $user->client_id === null
            && WorkspaceMember::query()->where('workspace_id', $issue->workspace_id)->where('user_id', $user->id)->exists();
    }

    /** A client contact sees only deliveries shared with them, on their own projects. */
    private function isClientOf(Request $request, Delivery $d): bool
    {
        $user = $request->user();
        if ($user === null || $user->client_id === null || ! $d->shared_with_client || $d->issue->project_id === null) {
            return false;
        }

        return Project::query()->withoutGlobalScopes()->whereKey($d->issue->project_id)
            ->where('client_id', $user->client_id)->exists();
    }
}
