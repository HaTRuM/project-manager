<?php

declare(strict_types=1);

namespace App\Modules\Review\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Review\Models\Delivery;
use App\Modules\Review\Support\DeliveryPresenter;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Deliveries waiting for review in the workspace: issue, who handed it in, summary, preview link, '
    .'evidence per acceptance criterion and media links. A QA agent can pre-check them and comment on the '
    .'issue (issues-comment); approving or returning is for humans (reviews-decide). Spanish `summary`.'
)]
class ReviewsList extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $rows = Delivery::query()
            ->where('status', Delivery::SUBMITTED)
            ->whereHas('issue', fn ($q) => $q->where('workspace_id', $workspace->id)
                ->whereHas('workflowState', fn ($s) => $s->whereNotIn('type', ['completed', 'canceled'])))
            ->with(['issue.team:id,key', 'submitter', 'media'])
            ->orderBy('created_at')
            ->limit(50)
            ->get()
            ->map(fn (Delivery $d): array => ['issue' => $d->issue->identifier(), 'title' => $d->issue->title] + DeliveryPresenter::present($d))
            ->all();

        return Response::json([
            'summary' => $rows === [] ? 'No hay entregas pendientes de revisión.'
                : count($rows).' entrega(s) por revisar: '.collect($rows)->pluck('issue')->implode(', ').'.',
            'deliveries' => $rows,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['workspace_slug' => $schema->string()];
    }
}
