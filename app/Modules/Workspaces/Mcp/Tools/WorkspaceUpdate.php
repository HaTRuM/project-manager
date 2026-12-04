<?php

declare(strict_types=1);

namespace App\Modules\Workspaces\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Rename the workspace or change its color, like its general settings page (workspace '
    .'owners/admins only). The slug (used in `workspace_slug`) does not change. Pass only what changes.'
)]
class WorkspaceUpdate extends Tool
{
    use ResolvesWorkspace;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($r = $this->roleRefusal($workspace, 'admin')) !== null) {
            return Response::error($r);
        }

        // Same rules as WorkspaceWriteController::update.
        $data = Validator::make($request->all(), [
            'name' => 'sometimes|required|string|max:60',
            'color' => 'sometimes|nullable|string|max:9|regex:/^#?[0-9A-Fa-f]{3,8}$/',
        ])->validate();

        if ($data === []) {
            return Response::error('No hay nada que cambiar: pasa name o color.');
        }

        $before = $workspace->name;
        $changed = [];
        if (array_key_exists('name', $data)) {
            $workspace->name = trim($data['name']);
            $changed[] = 'nombre';
        }
        if (array_key_exists('color', $data)) {
            $color = trim((string) $data['color']);
            if ($color !== '' && ! str_starts_with($color, '#')) {
                $color = '#'.$color;
            }
            $settings = is_array($workspace->settings) ? $workspace->settings : [];
            if ($color === '') {
                unset($settings['color']);
            } else {
                $settings['color'] = $color;
            }
            $workspace->settings = $settings;
            $changed[] = 'color';
        }

        DB::transaction(fn () => $workspace->save());

        return Response::json([
            'summary' => "Espacio «{$before}» actualizado: ".implode(', ', $changed)
                .($workspace->name !== $before ? " (ahora «{$workspace->name}»)" : '').'.',
            'workspace' => [
                'slug' => $workspace->slug,
                'name' => $workspace->name,
                'color' => $workspace->settings['color'] ?? null,
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('New workspace name (max 60).'),
            'color' => $schema->string()->description('Hex color, e.g. "#6366f1". Empty string removes it.'),
            'workspace_slug' => $schema->string()->description('Workspace to change. Get valid slugs from the `current` tool.'),
        ];
    }
}
