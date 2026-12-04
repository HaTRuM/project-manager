<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Support\IssueActivityRecorder;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Archive an issue (sets archived_at = now; it disappears from lists and the client portal). '
    .'Reversible: pass `unarchive: true` with the identifier to bring it back. Find the issue by '
    .'`identifier` (LAM-275) or `query` (title words); read back the identifier and title it returns.'
)]
class IssuesArchive extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'identifier' => 'nullable|string|max:255|required_without:query',
            'query' => 'nullable|string|max:255',
            'unarchive' => 'sometimes|boolean',
        ])->validate();

        [$issue, $error] = $this->resolveIssueRef($workspace, $data['identifier'] ?? null, $data['query'] ?? null);
        if ($issue === null) {
            return Response::error((string) $error);
        }

        $archive = empty($data['unarchive']);
        if (($issue->archived_at !== null) === $archive) {
            return Response::error($this->issueIdentifier($issue).' ya está '.($archive ? 'archivada' : 'activa').'. No se ha cambiado nada.');
        }

        // Same trail as the web (IssueWriteController::archive/unarchive).
        DB::transaction(function () use ($issue, $archive): void {
            $issue->forceFill(['archived_at' => $archive ? now() : null])->save();
            app(IssueActivityRecorder::class)->archived($issue, auth()->id(), $archive);
        });

        $identifier = $this->issueIdentifier($issue);
        $archived = $issue->archived_at !== null;

        return Response::json([
            'summary' => $archived
                ? "{$identifier} «{$issue->title}» archivada. Para deshacerlo: issues-archive con identifier {$identifier} y unarchive: true."
                : "{$identifier} «{$issue->title}» vuelve a estar activa.",
            'identifier' => $identifier,
            'title' => $issue->title,
            'archived' => $archived,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id (e.g. "LAM-275"). Needed to unarchive: archived issues are not found by title.'),
            'query' => $schema->string()->description('Words from the issue title (accents and case ignored); several matches return a list to choose from.'),
            'unarchive' => $schema->boolean()->description('If true, clears archived_at instead of setting it.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
