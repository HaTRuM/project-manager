<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Issues\Models\Issue;
use App\Modules\Issues\Support\IssueLinks;
use App\Modules\Review\Support\Criteria;
use App\Modules\Review\Support\ReviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Hand in your work on an issue for human review — instead of marking it done yourself. Give a '
    .'`summary` of what you did, a `preview_url` where it can be tried, and `evidence`: for each '
    .'acceptance criterion (by id or exact text, see issues-next) whether it is met and the proof '
    .'(test output, what to click…). The issue goes "in review" and leaves your queue; a human approves '
    .'it (it is completed) or returns it with feedback (issues-next gives it back). Screenshots, mockups '
    .'and videos: upload them afterwards with the `upload` command it returns. Spanish `summary` in the reply.'
)]
class IssuesSubmit extends Tool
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
            'summary' => 'required|string|max:20000',
            'preview_url' => 'nullable|url:https,http|max:1024',
            'evidence' => 'nullable|array|max:30',
            'evidence.*.criterion_id' => 'nullable|integer',
            'evidence.*.criterion' => 'nullable|string|max:1000',
            'evidence.*.met' => 'nullable|boolean',
            'evidence.*.note' => 'nullable|string|max:4000',
            'share_with_client' => 'nullable|boolean',
        ]);
        if ($v->fails()) {
            return Response::error($v->errors()->first());
        }
        $data = $v->validated();

        [$issue, $error] = $this->resolveIssueRef($workspace, $data['identifier'], null);
        if ($issue === null) {
            return Response::error((string) $error);
        }
        $issue = Issue::query()->with('team:id,key')->findOrFail($issue->getKey());

        $criteria = Criteria::of($issue);
        if ($criteria !== [] && empty($data['evidence'])) {
            return Response::error('Esta tarea tiene criterios de aceptación: pasa `evidence` con uno por criterio. Criterios: '
                .collect($criteria)->map(fn ($c) => "#{$c['id']} {$c['text']}")->implode('; '));
        }

        try {
            $delivery = app(ReviewService::class)->submit($issue, auth()->user(), $data['summary'], $data['preview_url'] ?? null, $data['evidence'] ?? []);
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->first());
        }
        if ($data['share_with_client'] ?? false) {
            $delivery->update(['shared_with_client' => true]);
        }

        $identifier = $issue->identifier();
        $uploadUrl = route('review.upload', ['delivery' => $delivery->id]);
        $unmet = collect($delivery->evidence)->where('met', false)->count();

        return Response::json([
            'delivery_id' => $delivery->id,
            'identifier' => $identifier,
            'status' => 'in_review',
            'summary' => "Entrega de {$identifier} enviada a revisión"
                .($unmet > 0 ? " ({$unmet} criterio(s) sin cumplir)" : '')
                .'. Pide otra tarea con issues-next mientras la revisan.',
            'tip' => collect(IssueLinks::of($issue))->contains('kind', IssueLinks::TRY) ? null
                : 'No hay ningún enlace para probarlo. Si existe, déjalo con issues-resources (kind "probar"); los diseños, con kind "diseno".',
            'upload' => [
                'url' => $uploadUrl,
                'how' => 'POST multipart, campo `file` (png, jpg, webp, gif, mp4, webm, mov; hasta 200 MB) y `caption` opcional, con tu mismo token.',
                'curl' => 'curl -fsS -H "Authorization: Bearer $AIMS_TOKEN" -F file=@captura.png -F caption="Pantalla final" '.$uploadUrl,
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('Issue id, e.g. "LAM-275".')->required(),
            'summary' => $schema->string()->description('What you did and how to try it, in Spanish.')->required(),
            'preview_url' => $schema->string()->description('Where a human can try the result (preview, staging). Also kept on the issue as a "probar" link. Designs and other links: issues-resources.'),
            'evidence' => $schema->array()->items($schema->object([
                'criterion_id' => $schema->integer(),
                'criterion' => $schema->string(),
                'met' => $schema->boolean(),
                'note' => $schema->string(),
            ]))->description('One entry per acceptance criterion: criterion_id (or exact text), met, note with the proof.'),
            'share_with_client' => $schema->boolean()->description('Also show this delivery in the client portal for their approval.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
