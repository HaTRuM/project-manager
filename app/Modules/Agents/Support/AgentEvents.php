<?php

declare(strict_types=1);

namespace App\Modules\Agents\Support;

use App\Models\User;
use App\Modules\Issues\Models\Issue;

final class AgentEvents
{
    /** @return array<string, mixed> */
    public static function issuePayload(Issue $issue, ?int $byUserId): array
    {
        $by = $byUserId ? User::query()->find($byUserId) : null;

        return [
            'issue' => [
                'identifier' => $issue->identifier(),
                'title' => $issue->title,
                'url' => url('/issues/'.$issue->identifier()),
            ],
            'by' => $by ? ['id' => $by->id, 'name' => $by->name, 'is_agent' => $by->isAgent()] : null,
            'next_step' => 'Llama a issues-next por MCP para recibir la tarea con sus instrucciones.',
        ];
    }
}
