<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Issues\Mcp\Tools\ResolvesIssueRefs;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Support\ReviewService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Approve or return the pending delivery of an issue. Humans only: agents get an error (quality is '
    .'signed off by a person). `decision`: "approve" completes the issue; "return" needs `feedback` and '
    .'sends it back to whoever did it. Spanish `summary`.'
)]
class ReviewsDecide extends Tool
{
    use ResolvesIssueRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (auth()->user()?->isAgent()) {
            return Response::error('Aprobar o devolver una entrega lo hace una persona. Deja tu revisión como comentario con issues-comment.');
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }

        $v = Validator::make($request->all(), [
            'identifier' => 'required|string|max:255',
            'decision' => 'required|in:approve,return',
            'feedback' => 'nullable|string|max:10000|required_if:decision,return',
        ]);
        if ($v->fails()) {
            return Response::error($v->errors()->first());
        }
        $data = $v->validated();

        [$issue, $error] = $this->resolveIssueRef($workspace, $data['identifier'], null);
        if ($issue === null) {
            return Response::error((string) $error);
        }
        $delivery = Delivery::query()->where('issue_id', $issue->id)->where('status', Delivery::SUBMITTED)->latest('id')->first();
        if ($delivery === null) {
            return Response::error($issue->identifier().' no tiene ninguna entrega pendiente de revisión.');
        }

        try {
            $data['decision'] === 'approve'
                ? app(ReviewService::class)->approve($delivery, auth()->user(), $data['feedback'] ?? null)
                : app(ReviewService::class)->return($delivery, auth()->user(), (string) $data['feedback']);
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->first());
        }

        return Response::json([
            'identifier' => $issue->identifier(),
            'decision' => $data['decision'],
            'summary' => $data['decision'] === 'approve'
                ? 'Entrega de '.$issue->identifier().' aprobada; la tarea queda completada.'
                : 'Entrega de '.$issue->identifier().' devuelta con tus comentarios.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->required(),
            'decision' => $schema->string()->enum(['approve', 'return'])->required(),
            'feedback' => $schema->string()->description('Required to return: what to change.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
