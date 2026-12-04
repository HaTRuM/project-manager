<?php

declare(strict_types=1);

namespace App\Modules\Initiatives\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Initiatives\Models\Initiative;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Partial update of an initiative. `initiative` is its slug or name (several matches are an error that '
    .'lists them). Send only the fields to change; "" clears description, owner, parent, icon and dates. '
    .'state=completed or canceled stamps completed_at; any other state clears it. `owner` is "me", an email '
    .'or a user id of a workspace member. `parent` nests it under another initiative (slug or name). '
    .'Projects are linked with `initiatives-projects`. Returns the initiative and a Spanish `summary`.'
)]
class InitiativesUpdate extends Tool
{
    use ResolvesInitiativeRefs;
    use ResolvesWorkspace;

    private const CLEARABLE = ['description', 'owner', 'parent', 'icon', 'start_date', 'target_date'];

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }

        [$initiative, $error] = $this->resolveInitiativeRef($workspace, $request->get('initiative'));
        if ($initiative === null) {
            return Response::error((string) $error);
        }

        $input = $request->all();
        foreach (self::CLEARABLE as $field) {
            if (array_key_exists($field, $input)) {
                $input[$field] = $this->blankToNull($input[$field]);
            }
        }

        $validator = Validator::make($input, [
            'name' => 'sometimes|required|string|max:200',
            'description' => 'sometimes|nullable|string',
            'state' => 'sometimes|required|in:planned,active,completed,canceled',
            'owner' => 'sometimes|nullable|string|max:255',
            'parent' => 'sometimes|nullable|string|max:200',
            'color' => 'sometimes|required|string|max:9',
            'icon' => 'sometimes|nullable|string|max:64',
            'start_date' => 'sometimes|nullable|date',
            'target_date' => 'sometimes|nullable|date',
        ], [
            'name.required' => 'El nombre no puede quedar vacío.',
            'state.in' => '`state` debe ser planned, active, completed o canceled.',
            'start_date.date' => 'start_date debe ser una fecha (AAAA-MM-DD).',
            'target_date.date' => 'target_date debe ser una fecha (AAAA-MM-DD).',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        $changes = array_intersect_key($data, array_flip(['name', 'description', 'state', 'color', 'icon', 'start_date', 'target_date']));

        if (array_key_exists('state', $data)) {
            if (in_array($data['state'], ['completed', 'canceled'], true)) {
                if ($initiative->completed_at === null) {
                    $changes['completed_at'] = now();
                }
            } else {
                $changes['completed_at'] = null;
            }
        }

        if (array_key_exists('owner', $data)) {
            $ownerId = $this->resolveWorkspaceMember($data['owner'], $workspace, (int) auth()->id());
            if ($ownerId === false) {
                return Response::error("«{$data['owner']}» no es miembro de este espacio de trabajo.");
            }
            $changes['owner_user_id'] = $ownerId;
        }

        if (array_key_exists('parent', $data)) {
            if ($data['parent'] === null) {
                $changes['parent_initiative_id'] = null;
            } else {
                [$parent, $error] = $this->resolveInitiativeRef($workspace, $data['parent']);
                if ($parent === null) {
                    return Response::error((string) $error);
                }
                if ($this->isSelfOrDescendant($parent, $initiative)) {
                    return Response::error("«{$parent->name}» no puede ser la iniciativa padre de «{$initiative->name}»: es ella misma o cuelga de ella.");
                }
                $changes['parent_initiative_id'] = $parent->id;
            }
        }

        if ($changes === []) {
            return Response::error('No has pasado ningún cambio.');
        }

        DB::transaction(fn () => $initiative->fill($changes)->save());

        $presented = $this->presentInitiative($initiative->fresh());

        return Response::json([
            'summary' => "Iniciativa «{$presented['name']}» actualizada ({$presented['state']}).",
            'initiative' => $presented,
        ]);
    }

    /** True when $candidate is $initiative itself or sits somewhere below it. */
    private function isSelfOrDescendant(Initiative $candidate, Initiative $initiative): bool
    {
        $seen = [];
        $node = $candidate;
        while ($node !== null && ! in_array($node->id, $seen, true)) {
            if ($node->id === $initiative->id) {
                return true;
            }
            $seen[] = $node->id;
            $node = $node->parent_initiative_id !== null
                ? Initiative::query()->withoutGlobalScopes()->where('workspace_id', $initiative->workspace_id)->find($node->parent_initiative_id)
                : null;
        }

        return false;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'initiative' => $schema->string()->description('Initiative slug or name.')->required(),
            'name' => $schema->string(),
            'description' => $schema->string()->description('Replaces the whole description; "" clears it.'),
            'state' => $schema->string()->enum(['planned', 'active', 'completed', 'canceled']),
            'owner' => $schema->string()->description('"me", email or numeric user id of a workspace member; "" clears it.'),
            'parent' => $schema->string()->description('Slug or name of the parent initiative; "" makes it top-level.'),
            'color' => $schema->string()->description('Hex color, e.g. "#6366f1".'),
            'icon' => $schema->string(),
            'start_date' => $schema->string()->description('YYYY-MM-DD; "" clears it.'),
            'target_date' => $schema->string()->description('YYYY-MM-DD; "" clears it.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
