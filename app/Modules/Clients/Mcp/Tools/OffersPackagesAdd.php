<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\OfferEditor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Add a package to a DRAFT offer: a block of work the client accepts or rejects on its own. `price` is '
    .'euros before VAT as said in Spain ("1250", "1.250,50"). Optional `issues`: tasks of THAT client\'s '
    .'projects, by identifier ("ENG-12") or title words; a task already in another live package is refused. '
    .'Optional `depends_on`: packages of the same client that must be done first — title, position in this '
    .'offer ("1"), or "2026-001 Title" for another offer. All or nothing: any bad reference writes nothing. '
    .'A package needs at least one task before the offer can be sent. Returns the offer and a Spanish `summary`.'
)]
class OffersPackagesAdd extends Tool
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

        [$offer, $error] = $this->resolveDraftOffer($workspace, (string) $request->get('offer', ''));
        if ($offer === null) {
            return Response::error((string) $error);
        }

        $validator = Validator::make($this->stringLists($request->all(), ['issues', 'depends_on']), OfferEditor::packageRules() + [
            'issues' => 'nullable|array|max:200',
            'issues.*' => 'string|max:255',
            'depends_on' => 'nullable|array|max:50',
            'depends_on.*' => 'string|max:255',
        ], [], OfferEditor::attributeNames());
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }
        $data = $validator->validated();

        try {
            $attributes = OfferEditor::packageAttributes($data);
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        [$issueIds, $error] = $this->resolveClientIssues($offer, $data['issues'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }
        [$dependencyIds, $error] = $this->resolveDependencies($offer, $data['depends_on'] ?? []);
        if ($error !== null) {
            return Response::error($error);
        }

        try {
            DB::transaction(function () use ($editor, $offer, $attributes, $issueIds, $dependencyIds): void {
                $package = $editor->addPackage($offer, $attributes);
                $editor->setIssues($package, $issueIds);
                $editor->setDependencies($package, $dependencyIds);
            });
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        $presented = $this->presentOffer($offer);
        $package = end($presented['packages']);

        return Response::json([
            'summary' => "Paquete {$package['position']} {$this->describePackage($package)} añadido al presupuesto {$presented['number']}.",
            'offer' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->description('Offer number ("2026-001"), words of its title, or its id.')->required(),
            'title' => $schema->string()->description('Package title the client sees.')->required(),
            'price' => $schema->string()->description('Euros before VAT: "1250", "1.250,50".')->required(),
            'description' => $schema->string()->description('What the package includes (markdown).'),
            'lead_time_days' => $schema->integer()->description('Delivery time in days.'),
            'issues' => $schema->array()->items($schema->string())->description('Historias (preferred: a whole historia brings its tasks, and the client reads its client_summary) or tasks of the client\'s projects: "ENG-12" or title words.'),
            'depends_on' => $schema->array()->items($schema->string())->description('Packages that must be done first: title, position in this offer, or "2026-001 Title".'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
