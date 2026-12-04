<?php

declare(strict_types=1);

namespace App\Modules\Agents\Support;

use App\Models\User;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Models\IssueActivity;
use App\Modules\Issues\Models\IssueSubscription;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Support\Collection;

/**
 * The human who should hear about an issue an agent needs them for (a
 * question, a delivery): whoever assigned it; else its creator if human;
 * else the workspace owners and admins. They get subscribed, so it lands
 * in their inbox and Telegram.
 */
final class WhoAnswers
{
    /** @return Collection<int, User> */
    public static function for(Issue $issue, int $exceptUserId): Collection
    {
        $workspaceId = $issue->workspace_id;
        $humanMember = fn (?int $id): ?User => $id === null || $id === $exceptUserId ? null : User::query()
            ->whereKey($id)
            ->where('is_agent', false)
            ->whereNull('client_id')
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspaceId)->select('user_id'))
            ->first();

        $assigner = IssueActivity::query()
            ->where('issue_id', $issue->id)
            ->where('kind', 'assigned')
            ->orderByDesc('occurred_at')
            ->get(['actor_user_id'])
            ->map(fn ($a) => $humanMember($a->actor_user_id))
            ->first(fn ($u) => $u !== null);
        if ($assigner !== null) {
            return collect([$assigner]);
        }
        if (($creator = $humanMember($issue->creator_user_id)) !== null) {
            return collect([$creator]);
        }

        return User::query()
            ->where('is_agent', false)
            ->whereKeyNot($exceptUserId)
            ->whereIn('id', WorkspaceMember::query()->where('workspace_id', $workspaceId)->whereIn('role', ['owner', 'admin'])->select('user_id'))
            ->get();
    }

    /** @return list<string> names subscribed */
    public static function subscribe(Issue $issue, int $exceptUserId): array
    {
        $humans = self::for($issue, $exceptUserId);
        foreach ($humans as $human) {
            IssueSubscription::query()->firstOrCreate(['issue_id' => $issue->id, 'user_id' => $human->id]);
        }

        return $humans->pluck('name')->all();
    }
}
