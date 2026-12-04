<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueStarter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Pick up an issue in one call. If it is not started yet: assigns it to the caller and moves it to '
    .'the team\'s first started state. Always returns the `branch` to work on (stored on the issue so a '
    .'pull request from that branch links itself) and a `brief`: title, description with its '
    .'acceptance criteria, branch and URL, ready to hand to a coding agent. Safe to repeat: an issue '
    .'already started, completed or canceled keeps its state and assignee (`changed: false`).'
)]
class IssuesStart extends Tool
{
    use PresentsBoardIssues;
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    /** State types an issue can still be started from. */
    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        $user = auth()->user();
        if ($user === null) {
            return Response::error('Unauthenticated.');
        }

        $data = Validator::make($request->all(), [
            'identifier' => 'nullable|string|max:255|required_without:query',
            'query' => 'nullable|string|max:255',
        ])->validate();

        [$found, $error] = $this->resolveIssueRef($workspace, $data['identifier'] ?? null, $data['query'] ?? null);
        if ($found === null) {
            return Response::error((string) $error);
        }

        $issue = Issue::query()->with(['team:id,key,color', 'workflowState'])->findOrFail($found->getKey());

        $result = app(IssueStarter::class)->start($issue, $user, $this->issueBranchName($issue));
        if (isset($result['error'])) {
            return Response::error($result['error']);
        }

        $issue = Issue::query()->with($this->boardIssueRelations())->findOrFail($issue->getKey());
        $row = $this->boardIssueRow($issue);
        $branch = $this->issueBranchName($issue);

        return Response::json([
            'identifier' => $row['identifier'],
            'changed' => $result['changed'],
            'state' => $row['state'],
            'assignee' => $row['assignee'],
            'branch' => $branch,
            'url' => $row['url'],
            'brief' => $this->brief($issue, $row['identifier'], $branch, $row['url']),
        ]);
    }

    /** The first message for an agent that will work the issue. */
    private function brief(Issue $issue, string $identifier, string $branch, string $url): string
    {
        $description = trim((string) $issue->description);

        return "# {$identifier}: {$issue->title}\n\n"
            .($description === '' ? '' : $description."\n\n")
            ."Branch: {$branch}\n"
            ."Issue: {$url}";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id (e.g. "LAM-275"). Omit it and pass `query` when you only know words of the title.'),
            'query' => $schema->string()->description('Words from the issue title (accents and case ignored); several matches return a list to choose from.'),
            'workspace_slug' => $schema->string()->description('Optional workspace override.'),
        ];
    }
}
