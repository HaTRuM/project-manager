<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Models\User;
use App\Modules\Agents\Jobs\DeliverAgentWebhook;
use App\Modules\Agents\Support\AgentEvents;
use App\Modules\Agents\Support\WhoAnswers;
use App\Modules\Issues\Models\Comment;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueActivityRecorder;
use App\Modules\Issues\Support\IssueLinks;
use App\Modules\Review\Models\Delivery;
use App\Modules\Teams\Models\WorkflowState;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The review loop. Submitting puts the issue "in review" (a flag, so team
 * workflows stay as they are) and takes it out of the worker's queue.
 * Approving completes it through the normal recorder (history, inbox,
 * Telegram). Returning clears the flag and leaves the feedback as a
 * comment, so issues-next hands it back with the feedback in view.
 */
final class ReviewService
{
    /**
     * @param  list<array{criterion_id?: int|null, criterion?: string|null, met?: bool|null, note?: string|null}>  $evidence
     */
    public function submit(Issue $issue, User $by, string $summary, ?string $previewUrl, array $evidence): Delivery
    {
        $criteria = collect(Criteria::of($issue));
        $normalised = [];
        foreach ($evidence as $e) {
            $id = isset($e['criterion_id']) ? (int) $e['criterion_id'] : null;
            if ($id === null && filled($e['criterion'] ?? null)) {
                $needle = mb_strtolower(trim((string) $e['criterion']));
                $id = $criteria->first(fn ($c) => mb_strtolower($c['text']) === $needle)['id'] ?? null;
            }
            if ($id === null || ! $criteria->contains('id', $id)) {
                throw ValidationException::withMessages(['evidence' => 'Una evidencia no corresponde a ningún criterio de la tarea. Criterios: '
                    .$criteria->map(fn ($c) => "#{$c['id']} {$c['text']}")->implode('; ')]);
            }
            $normalised[$id] = ['criterion_id' => $id, 'met' => (bool) ($e['met'] ?? true), 'note' => mb_substr(trim((string) ($e['note'] ?? '')), 0, 4000)];
        }

        return DB::transaction(function () use ($issue, $by, $summary, $previewUrl, $normalised): Delivery {
            // A new delivery replaces one still pending.
            Delivery::query()->where('issue_id', $issue->id)->where('status', Delivery::SUBMITTED)
                ->update(['status' => Delivery::SUPERSEDED]);

            $delivery = Delivery::query()->create([
                'issue_id' => $issue->id,
                'submitted_by_user_id' => $by->id,
                'summary' => $summary,
                'preview_url' => $previewUrl,
                'evidence' => array_values($normalised),
                'status' => Delivery::SUBMITTED,
            ]);
            $issue->forceFill(['in_review_since' => now(), 'waiting_reply_since' => null])->saveQuietly();
            if (filled($previewUrl)) {
                $known = collect(IssueLinks::of($issue))->firstWhere('url', $previewUrl);
                IssueLinks::save($issue, $known['name'] ?? 'Probarlo', $previewUrl, $known['kind'] ?? IssueLinks::TRY, $by->id);
            }

            // A visible trace, so the delivery reaches the inbox and Telegram
            // of whoever has to review it.
            $met = collect($normalised)->where('met', true)->count();
            $this->comment($issue, $by, "Entregado para revisar: {$summary}"
                .($previewUrl ? "\n\nProbarlo: {$previewUrl}" : '')
                .($normalised !== [] ? "\n\nCriterios cumplidos: {$met} de ".count($normalised).'.' : '')
                ."\n\nSe aprueba o devuelve en «Para decidir».");
            WhoAnswers::subscribe($issue, $by->id);

            return $delivery;
        });
    }

    public function approve(Delivery $delivery, User $by, ?string $note = null): void
    {
        $this->ensurePending($delivery);
        $issue = Issue::query()->with('team')->findOrFail($delivery->issue_id);

        DB::transaction(function () use ($delivery, $by, $note, $issue): void {
            $delivery->update(['status' => Delivery::APPROVED, 'decided_by_user_id' => $by->id, 'decided_at' => now(), 'feedback' => $note]);
            $issue->forceFill(['in_review_since' => null])->saveQuietly();
            $this->moveTo($issue, 'completed', $by);
            if (filled($note)) {
                $this->comment($issue, $by, "✅ Entrega aprobada. {$note}");
            }
        });
    }

    public function return(Delivery $delivery, User $by, string $feedback): void
    {
        $this->ensurePending($delivery);
        $issue = Issue::query()->findOrFail($delivery->issue_id);

        DB::transaction(function () use ($delivery, $by, $feedback, $issue): void {
            $delivery->update(['status' => Delivery::RETURNED, 'decided_by_user_id' => $by->id, 'decided_at' => now(), 'feedback' => $feedback]);
            $issue->forceFill(['in_review_since' => null])->saveQuietly();
            $this->comment($issue, $by, "↩️ Entrega devuelta: {$feedback}");
        });

        $assignee = $issue->assignee_user_id ? User::query()->find($issue->assignee_user_id) : null;
        if ($assignee?->isAgent()) {
            DeliverAgentWebhook::dispatch($assignee->id, 'delivery.returned', AgentEvents::issuePayload($issue, $by->id) + [
                'feedback' => mb_substr($feedback, 0, 2000),
            ])->afterCommit();
        }
    }

    /** Moves the issue to the team's first state of $type, through the recorder. */
    public function moveTo(Issue $issue, string $type, User $by): void
    {
        $state = WorkflowState::query()->where('team_id', $issue->team_id)->where('type', $type)->orderBy('position')->first();
        if ($state === null || $issue->workflow_state_id === $state->id) {
            return;
        }
        $recorder = app(IssueActivityRecorder::class);
        $snapshot = $recorder->snapshot($issue);
        $changes = ['workflow_state_id' => $state->id];
        if ($type === 'completed') {
            $changes['completed_at'] = now();
        } elseif ($type === 'canceled') {
            $changes['canceled_at'] = now();
        }
        $issue->fill($changes)->save();
        $recorder->record($issue->fresh(['labels']), $snapshot['before'], $snapshot['labelIds'], $by->id);
    }

    private function comment(Issue $issue, User $by, string $body): void
    {
        Comment::query()->create(['issue_id' => $issue->id, 'user_id' => $by->id, 'body' => $body, 'visibility' => 'internal']);
    }

    private function ensurePending(Delivery $delivery): void
    {
        if ($delivery->status !== Delivery::SUBMITTED) {
            throw ValidationException::withMessages(['delivery' => 'Esta entrega ya no está pendiente de revisión.']);
        }
    }
}
