<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\OfferEditor;
use App\Modules\Cycles\Models\Cycle;
use App\Modules\Teams\Models\Team;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Fill a package of a DRAFT offer with a sprint\'s tasks: adds every task of that sprint (cycle) that '
    .'belongs to the offer client\'s projects and is not already in another live package. It never removes '
    .'tasks and does not move anything into a sprint. The sprint is (team_key, number) like cycles-get; '
    .'omit `number` for the team\'s current sprint, and `team_key` when the workspace has one team. '
    .'`package` is its title or 1-based position in the offer (not its id). Returns the offer and a Spanish '
    .'`summary` with how many tasks were added.'
)]
class OffersPackagesAddSprint extends Tool
{
    use ResolvesWorkspace;
    use WritesOffers;

    public function handle(Request $request, OfferEditor $editor): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }

        $validator = Validator::make($request->all(), [
            'team_key' => 'nullable|string|max:16',
            'number' => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        [$offer, $error] = $this->resolveDraftOffer($workspace, (string) $request->get('offer', ''));
        if ($offer === null) {
            return Response::error((string) $error);
        }
        [$package, $error] = $this->resolvePackage($offer, (string) $request->get('package', ''));
        if ($package === null) {
            return Response::error((string) $error);
        }

        $teams = Team::query()->withoutGlobalScopes()->where('workspace_id', $workspace->id)->orderBy('key')->get(['id', 'key', 'name']);
        $teamKey = trim((string) ($data['team_key'] ?? ''));
        if ($teamKey === '') {
            if ($teams->count() !== 1) {
                return Response::error('Falta `team_key`: hay varios equipos ('.$teams->pluck('key')->implode(', ').').');
            }
            $team = $teams->first();
        } else {
            $team = $teams->first(fn (Team $t): bool => strcasecmp($t->key, $teamKey) === 0);
            if ($team === null) {
                return Response::error("Ningún equipo con la clave «{$teamKey}». Equipos: ".$teams->pluck('key')->implode(', ').'.');
            }
        }

        $cycles = Cycle::query()->where('team_id', $team->id);
        $cycle = isset($data['number'])
            ? $cycles->where('number', (int) $data['number'])->first()
            : $cycles->whereNull('completed_at')->where('starts_at', '<=', now())->where('ends_at', '>=', now())->orderByDesc('starts_at')->first();
        if ($cycle === null) {
            return Response::error(isset($data['number'])
                ? "{$team->key} no tiene el sprint {$data['number']}. Usa cycles-list para ver los suyos."
                : "{$team->key} no tiene ningún sprint en curso. Pasa `number` (cycles-list los muestra).");
        }

        $added = DB::transaction(fn (): int => $editor->addSprintIssues($package, $cycle));
        $presented = $this->presentOffer($offer);
        $row = collect($presented['packages'])->firstWhere('id', $package->id);

        return Response::json([
            'summary' => ($added === 1 ? '1 tarea' : "{$added} tareas").' de '.($cycle->name ?: "{$team->key} sprint {$cycle->number}")." en el paquete {$this->describePackage($row)} de {$presented['number']}."
                .($added === 0 ? ' El sprint no tiene tareas libres de los proyectos de este cliente.' : ''),
            'added' => $added,
            'offer' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->description('Offer number ("2026-001"), words of its title, or its id.')->required(),
            'package' => $schema->string()->description('Package title, or its 1-based position in the offer (not its id).')->required(),
            'team_key' => $schema->string()->description('Team of the sprint, e.g. "ENG". Optional with a single team.'),
            'number' => $schema->integer()->description('Sprint number in that team. Omit for the current sprint.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
