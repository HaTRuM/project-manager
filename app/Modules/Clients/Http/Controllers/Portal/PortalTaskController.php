<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Support\PortalPresenter;
use App\Modules\Clients\Support\PortalScope;
use App\Modules\Clients\Support\StaffNotifier;
use App\Modules\Clients\Support\Toast;
use App\Modules\Issues\Models\Comment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PortalTaskController
{
    public function show(Request $request, string $identifier): Response
    {
        $issue = PortalScope::issueByIdentifier($identifier);
        $issue->load([
            'team' => fn ($q) => $q->withoutGlobalScopes(),
            'workflowState',
            'project' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        // Show the épica only if it is itself visible to this client.
        $issue->setRelation('parent', $issue->parent_issue_id === null ? null
            : PortalScope::issues()->with(['team' => fn ($q) => $q->withoutGlobalScopes()])->find($issue->parent_issue_id));

        $comments = Comment::query()
            ->where('issue_id', $issue->id)
            ->where('visibility', 'client')
            ->with('user:id,name,client_id')
            ->orderBy('created_at')
            ->get()
            ->map(fn (Comment $c) => PortalPresenter::comment($c, (int) $request->user()->id));

        return Inertia::render('portal/Task', [
            'task' => PortalPresenter::task($issue),
            'comments' => $comments,
        ]);
    }

    public function comment(Request $request, string $identifier): RedirectResponse
    {
        $issue = PortalScope::issueByIdentifier($identifier);
        $data = $request->validate(['body' => ['required', 'string', 'max:10000']], [], ['body' => 'comentario']);

        $comment = Comment::query()->create([
            'issue_id' => $issue->id,
            'user_id' => $request->user()->id,
            'body' => $data['body'],
            'visibility' => 'client',
        ]);
        app(StaffNotifier::class)->clientCommented($comment, $issue, PortalScope::client());

        Toast::success('Comentario enviado.');

        return back();
    }
}
