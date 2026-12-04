<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\OfferEditor;
use App\Modules\Projects\Models\Project;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Create a draft offer (presupuesto) for a client. It gets the next number (e.g. "2026-004") and starts '
    .'empty: add packages with offers-packages-add, then send it with offers-send. `client` is its id or '
    .'words of its name or email (several matches are an error that lists them). Optional `project`: one of '
    .'THAT client\'s projects, by slug or name (it cannot be changed later). `vat_rate` is a percentage '
    .'(default 21). `valid_until` is a date (YYYY-MM-DD). Nothing is emailed. Returns the offer and a '
    .'Spanish `summary`.'
)]
class OffersCreate extends Tool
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

        $reference = trim((string) $request->get('client', ''));
        if ($reference === '') {
            return Response::error('Falta `client`: su id o palabras de su nombre o email.');
        }
        [$client, $error] = $this->resolveClient($workspace, $reference);
        if ($client === null) {
            return Response::error((string) $error);
        }

        $projectId = null;
        $projectRef = trim((string) $request->get('project', ''));
        if ($projectRef !== '') {
            $projects = Project::query()->withoutGlobalScopes()
                ->where('workspace_id', $workspace->id)
                ->where('client_id', $client->id)
                ->whereNull('deleted_at')
                ->get(['id', 'name', 'slug']);
            $matches = $projects->filter(fn (Project $p): bool => strcasecmp($p->slug, $projectRef) === 0
                || $this->normalizeText($p->name) === $this->normalizeText($projectRef));
            if ($matches->isEmpty()) {
                $matches = $projects->filter(fn (Project $p): bool => $this->matchesWords($p->name.' '.$p->slug, $projectRef));
            }
            if ($matches->count() !== 1) {
                $names = $projects->pluck('name')->implode(', ');

                return Response::error($matches->isEmpty()
                    ? "Ningún proyecto de {$client->displayName()} coincide con «{$projectRef}». Sus proyectos: ".($names !== '' ? $names : 'ninguno').'.'
                    : "Varios proyectos de {$client->displayName()} coinciden con «{$projectRef}»: ".$matches->pluck('name')->implode(', ').'. ¿Cuál?');
            }
            $projectId = $matches->first()->id;
        }

        $input = [
            'client_id' => $client->id,
            'project_id' => $projectId,
            'title' => $request->get('title'),
            'intro' => $request->get('intro'),
            'vat_rate' => $request->get('vat_rate'),
            'valid_until' => $request->get('valid_until'),
        ];
        $validator = Validator::make($input, OfferEditor::createRules($workspace, $client->id), [], OfferEditor::attributeNames());
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }

        $offer = $editor->create($workspace, $validator->validated(), (int) auth()->id());
        $presented = $this->presentOffer($offer);

        return Response::json([
            'summary' => "Presupuesto {$presented['number']} «{$presented['title']}» creado en borrador para {$presented['client']}"
                .($presented['project'] ? " (proyecto {$presented['project']})" : '')
                .", IVA {$presented['vat_rate']} %. Añade paquetes con offers-packages-add.",
            'offer' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'client' => $schema->string()->description('Client id, or words of its name or email.')->required(),
            'title' => $schema->string()->description('Offer title, e.g. "Fase 2 — reservas".')->required(),
            'intro' => $schema->string()->description('Introductory text the client reads (markdown).'),
            'project' => $schema->string()->description('Optional: one of the client\'s projects, by slug or name.'),
            'vat_rate' => $schema->integer()->description('VAT percentage, 0–100 (default 21).'),
            'valid_until' => $schema->string()->description('Last day the client can decide, YYYY-MM-DD.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
