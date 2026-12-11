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
    'Change a package of a DRAFT offer. `package` is its title or its position in the offer ("1" = first, '
    .'as listed by offers-get; NOT its id). Only what you pass changes: title, price (euros, "1.250,50"), '
    .'description, lead_time_days. Tasks: `add_issues` / `remove_issues`, or `issues` to replace the whole '
    .'list ([] empties it) — by identifier ("ENG-12") or title words, only tasks of the client\'s projects. '
    .'`depends_on` REPLACES the dependency list ([] removes all): title, position in this offer, or '
    .'"2026-001 Title" for another offer of the same client; cycles are refused. All or nothing. Returns the '
    .'offer and a Spanish `summary`.'
)]
class OffersPackagesUpdate extends Tool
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
        [$package, $error] = $this->resolvePackage($offer, (string) $request->get('package', ''));
        if ($package === null) {
            return Response::error((string) $error);
        }

        $all = $this->stringLists($request->all(), ['issues', 'add_issues', 'remove_issues', 'depends_on']);
        $lists = Validator::make($all, [
            'issues' => 'nullable|array|max:200',
            'issues.*' => 'string|max:255',
            'add_issues' => 'nullable|array|max:200',
            'add_issues.*' => 'string|max:255',
            'remove_issues' => 'nullable|array|max:200',
            'remove_issues.*' => 'string|max:255',
            'depends_on' => 'nullable|array|max:50',
            'depends_on.*' => 'string|max:255',
        ]);
        if ($lists->fails()) {
            return Response::error($lists->errors()->first());
        }
        if (array_key_exists('issues', $all) && (! empty($all['add_issues']) || ! empty($all['remove_issues']))) {
            return Response::error('Usa `issues` (lista completa) o `add_issues`/`remove_issues`, no ambos.');
        }

        $fields = array_intersect_key($all, array_flip(['title', 'price', 'description', 'lead_time_days']));
        $touchesLists = array_intersect_key($all, array_flip(['issues', 'add_issues', 'remove_issues', 'depends_on'])) !== [];
        if ($fields === [] && ! $touchesLists) {
            return Response::error('No hay nada que cambiar: pasa title, price, description, lead_time_days, issues, add_issues, remove_issues o depends_on.');
        }

        $attributes = null;
        if ($fields !== []) {
            $input = [
                'title' => $package->title,
                'description' => $package->description,
                'price' => number_format($package->price_cents / 100, 2, '.', ''),
                'lead_time_days' => $package->lead_time_days,
            ];
            foreach ($fields as $field => $value) {
                $input[$field] = $value === '' && $field !== 'title' && $field !== 'price' ? null : $value;
            }
            $validator = Validator::make($input, OfferEditor::packageRules(), [], OfferEditor::attributeNames());
            if ($validator->fails()) {
                return Response::error($validator->errors()->first());
            }
            try {
                $attributes = OfferEditor::packageAttributes($validator->validated());
            } catch (ValidationException $e) {
                return $this->validationError($e);
            }
        }

        $issueIds = null;
        $change = null;
        $error = null;
        if (array_key_exists('issues', $all)) {
            [$issueIds, $error] = $this->resolveClientIssues($offer, $all['issues'] ?? []);
        } elseif (! empty($all['add_issues']) || ! empty($all['remove_issues'])) {
            [$add, $error] = $this->resolveClientIssues($offer, $all['add_issues'] ?? []);
            if ($error === null) {
                [$remove, $error] = $this->resolveClientIssues($offer, $all['remove_issues'] ?? []);
                $change = [$add, $remove];
            }
        }
        if ($error !== null) {
            return Response::error($error);
        }

        $dependencyIds = null;
        if (array_key_exists('depends_on', $all)) {
            [$dependencyIds, $error] = $this->resolveDependencies($offer, $all['depends_on'] ?? []);
            if ($error !== null) {
                return Response::error($error);
            }
        }

        try {
            DB::transaction(function () use ($editor, $package, $attributes, $issueIds, $change, $dependencyIds): void {
                if ($attributes !== null) {
                    $package->update($attributes);
                }
                if ($issueIds !== null) {
                    $editor->setIssues($package, $issueIds);
                }
                if ($change !== null) {
                    $editor->changeIssues($package, ...$change);
                }
                if ($dependencyIds !== null) {
                    $editor->setDependencies($package, $dependencyIds);
                }
            });
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        $presented = $this->presentOffer($offer);
        $row = collect($presented['packages'])->firstWhere('id', $package->id);

        return Response::json([
            'summary' => "Paquete {$row['position']} actualizado en {$presented['number']}: {$this->describePackage($row)}.",
            'offer' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->description('Offer number ("2026-001"), words of its title, or its id.')->required(),
            'package' => $schema->string()->description('Package title, or its 1-based position in the offer (not its id).')->required(),
            'title' => $schema->string(),
            'price' => $schema->string()->description('Euros before VAT: "1250", "1.250,50".'),
            'description' => $schema->string(),
            'lead_time_days' => $schema->integer(),
            'issues' => $schema->array()->items($schema->string())->description('Replace all: historias (preferred: a whole historia brings its tasks and the client reads its client_summary) or tasks. "ENG-12" or title words. [] empties it.'),
            'add_issues' => $schema->array()->items($schema->string())->description('Historias or tasks to add.'),
            'remove_issues' => $schema->array()->items($schema->string())->description('Historias or tasks to take out.'),
            'depends_on' => $schema->array()->items($schema->string())->description('Replace all dependencies: title, position in this offer, or "2026-001 Title". [] removes them.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
