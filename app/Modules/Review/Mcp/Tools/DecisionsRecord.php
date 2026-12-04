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
    'Record which variant of an intent wins and WHY (humans only). Approves the winner, cancels the other '
    .'variants (their deliveries, mockups and videos stay as part of the record) and completes the intent. '
    .'`winner`: the variant letter ("B") or identifier. Spanish `summary`.'
)]
class DecisionsRecord extends Tool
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
            return Response::error('La decisión la toma una persona. Deja tu recomendación como comentario con issues-comment.');
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }
        $v = Validator::make($request->all(), [
            'identifier' => 'required|string|max:255',
            'winner' => 'required|string|max:255',
            'rationale' => 'required|string|max:10000',
        ]);
        if ($v->fails()) {
            return Response::error($v->errors()->first());
        }
        $data = $v->validated();

        [$intent, $error] = $this->resolveIssueRef($workspace, $data['identifier'], null);
        if ($intent === null) {
            return Response::error((string) $error);
        }
        $variants = Issue::query()->where('parent_issue_id', $intent->id)->whereNotNull('variant_label')->with('team:id,key')->get();
        $w = strtoupper(trim($data['winner']));
        $winner = $variants->first(fn (Issue $i) => $i->variant_label === $w || strtoupper($i->identifier()) === $w);
        if ($winner === null) {
            return Response::error('No hay variante «'.$data['winner'].'». Variantes: '.$variants->map(fn ($i) => $i->variant_label.' ('.$i->identifier().')')->implode(', '));
        }

        try {
            app(Variants::class)->decide(Issue::query()->findOrFail($intent->id), $winner, auth()->user(), $data['rationale']);
        } catch (ValidationException $e) {
            return Response::error(collect($e->errors())->flatten()->first());
        }

        return Response::json([
            'intent' => $intent->identifier(),
            'winner' => $winner->identifier(),
            'summary' => 'Decidido: gana la variante '.$winner->variant_label.' ('.$winner->identifier().'). '
                .'El resto quedan canceladas y su material se conserva en el registro.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'identifier' => $schema->string()->description('The intent issue.')->required(),
            'winner' => $schema->string()->description('Variant letter ("B") or identifier.')->required(),
            'rationale' => $schema->string()->description('Why this one: what you saw that decided it.')->required(),
            'workspace_slug' => $schema->string(),
        ];
    }
}
