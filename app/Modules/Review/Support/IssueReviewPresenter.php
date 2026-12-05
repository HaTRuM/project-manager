<?php

declare(strict_types=1);

namespace App\Modules\Review\Support;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Models\Delivery;
use App\Modules\Workspaces\Models\Workspace;
use App\Modules\Workspaces\Models\WorkspaceMember;
use App\Modules\Workspaces\Support\WorkspaceRole;

/** The "intent and quality" block of the issue page. */
final class IssueReviewPresenter
{
    /** @return array<string, mixed> */
    public static function for(Issue $issue, Workspace $workspace): array
    {
        $parent = $issue->variant_label !== null && $issue->parent_issue_id
            ? Issue::query()->with('team:id,key')->find($issue->parent_issue_id) : null;

        return [
            'criteria' => Criteria::of($issue),
            'questions' => Questions::of($issue),
            'appetite' => $issue->appetite,
            'in_review' => $issue->in_review_since !== null,
            'variant_label' => $issue->variant_label,
            'variant_of' => $parent ? ['identifier' => $parent->identifier(), 'title' => $parent->title] : null,
            'deliveries' => Delivery::query()->where('issue_id', $issue->id)
                ->with(['submitter', 'decider', 'media', 'issue'])->orderByDesc('id')->get()
                ->map(fn (Delivery $d) => DeliveryPresenter::present($d))->values(),
            'comparison' => $issue->variant_label === null ? Variants::comparison($issue) : null,
            'members' => User::query()
                ->whereNull('client_id')->whereNull('disabled_at')
                ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspace->id)->whereIn('role', ['owner', 'admin', 'member'])->select('user_id'))
                ->orderByDesc('is_agent')->orderBy('name')->get(['id', 'name', 'is_agent'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'is_agent' => (bool) $u->is_agent])->values(),
            'can_decide' => WorkspaceRole::of($workspace) !== 'guest',
        ];
    }
}
