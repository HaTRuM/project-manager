<?php

declare(strict_types=1);

namespace App\Modules\Views\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Delete a saved issue view for good (only its author may; issues are not touched). Two steps: '
    .'a call without `confirm: true` deletes NOTHING and says which view would go — read it to the '
    .'user, then repeat with `confirm: true`. Pick the view by name or id from `views-list`.'
)]
class ViewsDelete extends Tool
{
    use ResolvesViewRefs;
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        $data = Validator::make($request->all(), [
            'view' => 'required|string|max:200',
            'confirm' => 'sometimes|boolean',
        ])->validate();

        [$view, $error] = $this->resolveOwnView($workspace, (int) auth()->id(), $data['view']);
        if ($view === null) {
            return Response::error((string) $error);
        }

        $what = "la vista «{$view->name}» ({$view->scope?->value}, id {$view->id})";
        if (! in_array($data['confirm'] ?? false, [true, 1, '1', 'true'], true)) {
            $audience = $view->scope?->value === 'personal' ? '' : ' Dejará de verla todo el que la usa.';

            return Response::error("No se ha borrado nada. Se borraría {$what}; no se puede deshacer.{$audience} "
                ."Confírmalo con el usuario y repite con view: \"{$view->id}\" y confirm: true.");
        }

        DB::transaction(fn () => $view->delete());

        return Response::json([
            'summary' => 'Borrada '.$what.'.',
            'deleted' => ['id' => $view->id, 'name' => $view->name],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'view' => $schema->string()->required()->description('View name (case ignored) or id.'),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the preview returned by a first call without it.'),
            'workspace_slug' => $schema->string()->description('Workspace slug. Get valid slugs from the `current` tool.'),
        ];
    }
}
