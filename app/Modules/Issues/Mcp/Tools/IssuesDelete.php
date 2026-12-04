<?php

declare(strict_types=1);

namespace App\Modules\Issues\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Move an issue to the trash (soft delete; it can be restored from the web trash). Two steps on '
    .'purpose, so a misheard voice command never deletes anything: a call without `confirm: true` '
    .'deletes NOTHING and returns which issue would go — read it back to the user and ask. Only then '
    .'call again with the exact `identifier` and `confirm: true`. An issue found by `query` (title '
    .'words) is never deleted in that same call. Prefer `issues-archive` when the user just wants it '
    .'out of the way.'
)]
class IssuesDelete extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }

        $data = Validator::make($request->all(), [
            'identifier' => 'nullable|string|max:255|required_without:query',
            'query' => 'nullable|string|max:255',
            'confirm' => 'sometimes|boolean',
        ])->validate();

        [$issue, $error, $byTitle] = $this->resolveIssueRef($workspace, $data['identifier'] ?? null, $data['query'] ?? null);
        if ($issue === null) {
            return Response::error((string) $error);
        }

        $identifier = $this->issueIdentifier($issue);
        $what = "{$identifier} «{$issue->title}»";
        $confirmed = in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true);

        if ($byTitle || ! $confirmed) {
            return Response::error(
                "No se ha borrado nada. Se enviaría a la papelera {$what}. "
                ."Confírmalo con el usuario y repite con identifier: \"{$identifier}\" y confirm: true."
            );
        }

        $issue->delete();

        return Response::json([
            'summary' => "{$what} está en la papelera. Se puede restaurar desde la web.",
            'identifier' => $identifier,
            'deleted' => true,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Exact issue id (e.g. "LAM-275"). Required to actually delete.'),
            'query' => $schema->string()->description('Words from the issue title — only previews which issue would be deleted.'),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the issue read back by a first call without it.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
