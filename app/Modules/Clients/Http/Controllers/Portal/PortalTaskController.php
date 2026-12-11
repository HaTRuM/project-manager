<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Support\PortalPresenter;
use App\Modules\Clients\Support\PortalScope;
use App\Modules\Clients\Support\StaffNotifier;
use App\Modules\Clients\Support\Toast;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\WorkTree;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Support\EvidenceMedia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class PortalTaskController
{
    public function show(string $identifier): Response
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
            ->map(fn (Comment $c) => PortalPresenter::comment($c, PortalScope::viewerId()));

        // Only deliveries a teammate chose to show; no evidence notes or reviewer feedback.
        $deliveries = Delivery::query()
            ->where('issue_id', $issue->id)
            ->where('shared_with_client', true)
            ->whereNot('status', Delivery::SUPERSEDED)
            ->with('media')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Delivery $d): array => [
                'id' => $d->id,
                'summary' => $d->summary,
                'preview_url' => $d->preview_url,
                'submitted_at' => $d->created_at?->toIso8601String(),
                'media' => EvidenceMedia::present($d),
                'client_verdict' => $d->client_verdict,
                'client_note' => $d->client_note,
            ])->values();

        $tree = PortalScope::tree($issue->project_id);
        $below = $tree->children($issue);

        return Inertia::render('portal/Task', [
            'task' => PortalPresenter::task($issue),
            // Only for historias and épicas: how far it is and what is inside.
            'group' => $tree->isTask($tree->find($issue->id) ?? $issue) ? null : PortalPresenter::group($tree, $issue) + [
                'children' => $below->map(fn (Issue $c): array => PortalPresenter::taskSummary($c) + [
                    'progress' => $tree->isTask($c) ? null : WorkTree::progress($tree->leaves($c)),
                ]),
            ],
            'comments' => $comments,
            'deliveries' => $deliveries,
        ]);
    }

    /**
     * The client's view on a delivery shown to them. It is a signal for the
     * team (and a comment they see), never a sign-off: a teammate approves.
     */
    public function verdict(Request $request, string $identifier, int $delivery): RedirectResponse
    {
        $issue = PortalScope::issueByIdentifier($identifier);
        $d = Delivery::query()->where('issue_id', $issue->id)->where('shared_with_client', true)->find($delivery);
        abort_if($d === null, 404);
        $data = $request->validate([
            'verdict' => ['required', 'in:approved,changes'],
            'note' => ['nullable', 'string', 'max:5000', 'required_if:verdict,changes'],
        ], [], ['note' => 'qué cambiarías']);

        $d->update(['client_verdict' => $data['verdict'], 'client_note' => $data['note'] ?? null, 'client_verdict_at' => now()]);
        $comment = Comment::query()->create([
            'issue_id' => $issue->id,
            'user_id' => $request->user()->id,
            'body' => ($data['verdict'] === 'approved' ? '👍 Me parece bien.' : '✏️ Pido cambios.')
                .(filled($data['note'] ?? null) ? ' '.$data['note'] : ''),
            'visibility' => 'client',
        ]);
        app(StaffNotifier::class)->clientCommented($comment, $issue, PortalScope::client());
        Toast::success('Gracias, se lo hemos hecho llegar al equipo.');

        return back();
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
