<?php

declare(strict_types=1);

namespace App\Modules\Review\Http\Controllers;

use App\Modules\Changes\Support\ChangeQueries;
use App\Modules\Clients\Support\Toast;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueLinks;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Models\IssueQuestion;
use App\Modules\Review\Support\Criteria;
use App\Modules\Review\Support\DeliveryPresenter;
use App\Modules\Review\Support\EvidenceMedia;
use App\Modules\Review\Support\Ideas;
use App\Modules\Review\Support\Metrics;
use App\Modules\Review\Support\Questions;
use App\Modules\Review\Support\ReviewService;
use App\Modules\Review\Support\Variants;
use App\Modules\Teams\Models\Team;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Support\WorkspaceRole;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Para decidir": everything waiting for a human judgement in one place —
 * agents' questions, deliveries to approve or return, and intents whose
 * variants are ready to compare — plus the quality metrics.
 */
final class DecideController
{
    public function __construct(private readonly ReviewService $review) {}

    public function index(Request $request): Response
    {
        $ws = $this->workspace();

        // Questions: each open one on its own, grouped by issue. Older single
        // questions (a comment and the waiting flag) still show as one.
        $questions = Issue::query()->where('workspace_id', $ws->id)
            ->where(fn ($q) => $q->whereNotNull('waiting_reply_since')
                ->orWhereHas('questions', fn ($qq) => $qq->whereNull('answered_at')))
            ->with(['team:id,key', 'assignee:id,name,is_agent'])->orderByRaw('waiting_reply_since is null, waiting_reply_since')->limit(50)->get()
            ->map(function (Issue $i): array {
                $items = array_values(array_filter(Questions::of($i), fn ($q) => $q['answered_at'] === null));
                $legacy = $items === []
                    ? Comment::query()->where('issue_id', $i->id)->where('is_question', true)->latest('id')->first()
                    : null;

                return [
                    'identifier' => $i->identifier(), 'title' => $i->title,
                    'asked_by' => $items[0]['asked_by'] ?? $legacy?->user?->name ?? $i->assignee?->name,
                    'question' => $legacy?->body,
                    'items' => $items,
                    'since' => $i->waiting_reply_since?->toIso8601String(),
                ];
            })->values();

        $pending = Delivery::query()->where('status', Delivery::SUBMITTED)
            ->whereHas('issue', fn ($q) => $q->where('workspace_id', $ws->id)
                ->whereHas('workflowState', fn ($s) => $s->whereNotIn('type', ['completed', 'canceled'])))
            ->with(['issue.team:id,key', 'issue.parent', 'submitter', 'media'])->orderBy('created_at')->get();

        // Variants are compared together, under their intent.
        $intentIds = $pending->filter(fn (Delivery $d) => $d->issue->variant_label !== null)->pluck('issue.parent_issue_id')->unique();
        $comparisons = Issue::query()->whereIn('id', $intentIds)->with('team:id,key')->get()
            ->map(fn (Issue $intent): array => [
                'identifier' => $intent->identifier(), 'title' => $intent->title,
                'criteria' => Criteria::of($intent),
            ] + (Variants::comparison($intent) ?? []))->values();

        $reviews = $pending->filter(fn (Delivery $d) => $d->issue->variant_label === null)
            ->map(fn (Delivery $d): array => [
                'issue' => ['identifier' => $d->issue->identifier(), 'title' => $d->issue->title, 'appetite' => $d->issue->appetite],
                'changes' => self::changesLine($d->issue, $ws),
                // The delivery card already has its own "Probarlo" button.
                'links' => array_values(array_filter(IssueLinks::of($d->issue), fn (array $l) => $l['kind'] !== null && $l['url'] !== $d->preview_url)),
            ] + DeliveryPresenter::present($d))->values();

        $ideas = Ideas::pending($ws)->with(['team:id,key', 'workflowState', 'labels', 'project:id,name', 'creator:id,name,is_agent'])
            ->orderBy('created_at')->limit(50)->get()->map(fn (Issue $i) => Ideas::present($i))->values();

        return Inertia::render('decide/Index', [
            'questions' => $questions,
            'ideas' => $ideas,
            'reviews' => $reviews,
            'comparisons' => $comparisons,
            'metrics' => Metrics::for($ws),
            'can_decide' => WorkspaceRole::of($ws) !== 'guest',
        ]);
    }

    public function approve(Request $request, int $delivery): RedirectResponse
    {
        $d = $this->delivery($delivery, editor: true);
        $data = $request->validate(['note' => ['nullable', 'string', 'max:10000']]);
        $this->review->approve($d, $request->user(), $data['note'] ?? null);
        Toast::success('Entrega aprobada: la tarea queda completada.');

        return back();
    }

    public function return(Request $request, int $delivery): RedirectResponse
    {
        $d = $this->delivery($delivery, editor: true);
        $data = $request->validate(['feedback' => ['required', 'string', 'max:10000']], [], ['feedback' => 'qué cambiar']);
        $this->review->return($d, $request->user(), $data['feedback']);
        Toast::success('Entrega devuelta con tus comentarios.');

        return back();
    }

    public function share(Request $request, int $delivery): RedirectResponse
    {
        $d = $this->delivery($delivery, editor: true);
        $d->update(['shared_with_client' => $request->boolean('shared', true)]);
        Toast::success($d->shared_with_client ? 'Visible para el cliente en su portal.' : 'Ya no la ve el cliente.');

        return back();
    }

    public function upload(Request $request, int $delivery): RedirectResponse
    {
        $d = $this->delivery($delivery, editor: false);
        $request->validate([
            'file' => ['required', 'file', 'max:'.(EvidenceMedia::MAX_MB * 1024)],
            'caption' => ['nullable', 'string', 'max:200'],
        ]);
        EvidenceMedia::attach($d, $request->file('file'), $request->input('caption'));
        Toast::success('Añadido a la entrega.');

        return back();
    }

    public function criteria(Request $request, string $identifier): RedirectResponse
    {
        $issue = $this->issue($identifier);
        $data = $request->validate(['criteria' => ['present', 'array', 'max:30'], 'criteria.*' => ['nullable', 'string', 'max:1000']]);
        Criteria::replace($issue, array_map('strval', array_filter($data['criteria'], 'filled')));

        return back();
    }

    public function variants(Request $request, string $identifier): RedirectResponse
    {
        $ws = $this->workspace();
        WorkspaceRole::ensureEditor($ws);
        $issue = $this->issue($identifier);
        $members = WorkspaceMember::query()->where('workspace_id', $ws->id)->pluck('user_id')->all();
        $data = $request->validate([
            'count' => ['required', 'integer', 'min:2', 'max:5'],
            'assignees' => ['nullable', 'array', 'max:5'],
            'assignees.*' => ['nullable', 'integer', Rule::in($members)],
            'brief' => ['nullable', 'string', 'max:5000'],
        ]);
        $made = app(Variants::class)->create($issue, $request->user(), (int) $data['count'], array_values($data['assignees'] ?? []), $data['brief'] ?? null);
        Toast::success($made->count().' variantes creadas: '.$made->map->identifier()->implode(', ').'.');

        return back();
    }

    public function decide(Request $request, string $identifier): RedirectResponse
    {
        WorkspaceRole::ensureEditor($this->workspace());
        $intent = $this->issue($identifier);
        $data = $request->validate([
            'winner' => ['required', 'string', 'max:2'],
            'rationale' => ['required', 'string', 'max:10000'],
        ], [], ['rationale' => 'por qué']);
        $winner = Issue::query()->where('parent_issue_id', $intent->id)->where('variant_label', strtoupper($data['winner']))->first();
        abort_if($winner === null, 404);
        app(Variants::class)->decide($intent, $winner, $request->user(), $data['rationale']);
        Toast::success("Decidido: variante {$winner->variant_label}. Queda en el registro con su porqué.");

        return back();
    }

    private function delivery(int $id, bool $editor): Delivery
    {
        $ws = $this->workspace();
        if ($editor) {
            WorkspaceRole::ensureEditor($ws, 'Los invitados no pueden revisar entregas.');
        }
        $d = Delivery::query()->with('issue')->find($id);
        abort_if($d === null || $d->issue === null || $d->issue->workspace_id !== $ws->id, 404);

        return $d;
    }

    private function issue(string $identifier): Issue
    {
        $ws = $this->workspace();
        abort_unless(preg_match('/^([A-Za-z]+)-(\d+)$/', $identifier, $m) === 1, 404);
        $team = Team::query()->where('workspace_id', $ws->id)->where('key', strtoupper($m[1]))->first();
        $issue = $team ? Issue::query()->where('team_id', $team->id)->where('number', (int) $m[2])->first() : null;
        abort_if($issue === null, 404);

        return $issue;
    }

    private function workspace(): Workspace
    {
        $ws = app()->bound('current.workspace') ? app('current.workspace') : null;
        if (! $ws instanceof Workspace) {
            throw new NotFoundHttpException;
        }

        return $ws;
    }

    /** One line of "what it touched" for a delivery, null without a linked PR. */
    private static function changesLine(Issue $issue, Workspace $ws): ?array
    {
        if (ChangeQueries::prIdsForIssues([$issue->id]) === []) {
            return null;
        }
        $c = ChangeQueries::forIssue($issue, $ws);

        return [
            'files' => $c['files'],
            'modules' => array_slice(array_column($c['modules'], 'module'), 0, 4),
            'untested' => $c['untested'],
            'tests' => count($c['tests']),
            'collisions' => count($c['collisions']),
        ];
    }

    public function answer(Request $request, IssueQuestion $question): RedirectResponse
    {
        $ws = $this->workspace();
        WorkspaceRole::ensureEditor($ws);
        abort_if($question->issue === null || $question->issue->workspace_id !== $ws->id, 404);
        $data = $request->validate(['answer' => 'required|string|max:10000']);

        $last = Questions::answer($question, $request->user(), $data['answer']);

        return back()->with('success', $last ? 'Respondidas todas: las respuestas van a la tarea.' : 'Respondida.');
    }

    public function idea(Request $request, string $identifier): RedirectResponse
    {
        WorkspaceRole::ensureEditor($this->workspace());
        $issue = $this->issue($identifier);
        abort_unless(Ideas::isIdea($issue) && $issue->workflowState?->type === 'triage', 404);
        $data = $request->validate([
            'decision' => ['required', Rule::in(['tarea', 'historia', 'descartar'])],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        if ($data['decision'] === 'descartar') {
            Ideas::discard($issue, $request->user(), $data['reason'] ?? null);
            Toast::success("{$issue->identifier()} descartada.");
        } else {
            Ideas::accept($issue, $request->user(), $data['decision']);
            Toast::success($data['decision'] === 'historia'
                ? "{$issue->identifier()} entra como historia de usuario, en el backlog."
                : "{$issue->identifier()} entra como tarea, en pendiente.");
        }

        return back();
    }
}
