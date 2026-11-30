<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\SupportTicketFile;
use App\Modules\Projects\Models\Project;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Screenshots attached to tickets live on the private disk and are only
 * served here: to members of the workspace, or to contacts of the client
 * that owns the project. Everyone else gets a 404.
 */
final class SupportFileController
{
    public function __invoke(Request $request, int $file): StreamedResponse
    {
        $f = SupportTicketFile::query()->with('ticket.issue')->findOrFail($file);
        $issue = $f->ticket?->issue;
        abort_if($issue === null || $issue->deleted_at !== null, 404);

        $user = $request->user();
        $allowed = $user->client_id === null
            ? WorkspaceMember::query()->where('workspace_id', $issue->workspace_id)->where('user_id', $user->id)->exists()
            : $user->disabled_at === null && Project::query()->withoutGlobalScopes()
                ->whereKey($issue->project_id)->where('client_id', $user->client_id)->exists();
        abort_unless($allowed, 404);

        return Storage::disk($f->disk)->response($f->path, 'captura-'.$f->id.'.'.pathinfo($f->path, PATHINFO_EXTENSION), [
            'Content-Type' => $f->mime,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => 'sandbox',
            'Cache-Control' => 'private, max-age=600',
        ], 'inline');
    }
}
