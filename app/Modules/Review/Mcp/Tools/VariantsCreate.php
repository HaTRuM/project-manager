<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Issues\Models\Issue;
use App\Modules\Review\Support\Variants;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Try several versions instead of debating: creates 2–5 variants (A, B, C…) of an intent as sub-issues '
    .'with its acceptance criteria, each optionally assigned (`assignees`: names, e.g. agents, one per variant). '
    .'Each variant is built and handed in (issues-submit) like any issue; then a human compares them on '
    .'"Para decidir" and the winner is recorded with decisions-record. Spanish `summary`.'
)]
class VariantsCreate extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        $v = Validator::make($request->all(), [
            'identifier' => 'required|string|max:255',
            'count' => 'nullable|integer|min:2|max:5',
            'assignees' => 'nullable|array|max:5',
            'assignees.*' => 'nullable|string|max:255',
            'brief' => 'nullable|string|max:5000',
        ]);
        if ($v->fails()) {
            return Response::error($v->errors()->first());
        }
        $data = $v->validated();

        [$intent, $error] = $this->resolveIssueRef($workspace, $data['identifier'], null);
        if ($intent === null) {
            return Response::error((string) $error);
        }
        $assignees = [];
        foreach ($data['assignees'] ?? [] as $ref) {
            if ($ref === null || trim($ref) === '') {
                $assignees[] = null;

                continue;
            }
            $id = $this->resolveWorkspaceMember($ref, $workspace, (int) auth()->id());
            if (! is_int($id)) {
                return Response::error("No encuentro a «{$ref}» en el espacio. Usa el nombre de un agente, un email o \"me\".");
            }
            $assignees[] = $id;
        }
        $count = (int) ($data['count'] ?? max(count($assignees), 3));

        try {
            $made = app(Variants::class)->create(Issue::query()->findOrFail($intent->id), auth()->user(), $count, $assignees, $data['brief'] ?? null);
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->first());
        }

        return Response::json([
            'intent' => $intent->identifier(),
            'variants' => $made->map(fn (Issue $i) => ['label' => $i->variant_label, 'identifier' => $i->identifier()])->values()->all(),
            'summary' => $made->count().' variantes de '.$intent->identifier().': '.$made->map->identifier()->implode(', ').'.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('The intent issue, e.g. "LAM-275".')->required(),
            'count' => $schema->integer()->description('How many variants, 2–5 (default: one per assignee, or 3).'),
            'assignees' => $schema->array()->items($schema->string())->description('One per variant: agent name, email or "me".'),
            'brief' => $schema->string()->description('Extra direction for all variants (what to explore).'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
