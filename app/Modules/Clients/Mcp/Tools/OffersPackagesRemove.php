<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\OfferPackage;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Delete a package from a DRAFT offer (for good; its tasks stay, they are just no longer in it). Two '
    .'steps: a call without `confirm: true` deletes NOTHING and says which package would go and which '
    .'packages depend on it — read it back to the user and ask; then call again with `confirm: true`. '
    .'`package` is its title or its 1-based position in the offer (not its id).'
)]
class OffersPackagesRemove extends Tool
{
    use ResolvesWorkspace;
    use WritesOffers;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace, 'editor')) !== null) {
            return Response::error($refusal);
        }

        $data = Validator::make($request->all(), ['confirm' => 'sometimes|boolean']);
        if ($data->fails()) {
            return Response::error($data->errors()->first());
        }

        [$offer, $error] = $this->resolveDraftOffer($workspace, (string) $request->get('offer', ''));
        if ($offer === null) {
            return Response::error((string) $error);
        }
        [$package, $error] = $this->resolvePackage($offer, (string) $request->get('package', ''));
        if ($package === null) {
            return Response::error((string) $error);
        }

        $row = collect($this->presentOffer($offer)['packages'])->firstWhere('id', $package->id);
        $what = "el paquete {$row['position']} {$this->describePackage($row)} del presupuesto {$offer->number}";
        $dependents = $package->dependents()->with(['offer' => fn ($q) => $q->withoutGlobalScopes()])->get()
            ->map(fn (OfferPackage $p): string => $p->offer_id === $offer->id ? "«{$p->title}»" : "«{$p->title}» ({$p->offer->number})");

        if (! in_array($request->get('confirm'), [true, 1, '1', 'true'], true)) {
            return Response::error(
                "No se ha borrado nada. Se borraría {$what}."
                .($dependents->isNotEmpty() ? ' Dejarían de depender de él: '.$dependents->implode(', ').'.' : '')
                .' Confírmalo con el usuario y repite con confirm: true.'
            );
        }

        DB::transaction(fn () => $package->delete());
        $presented = $this->presentOffer($offer);

        return Response::json([
            'summary' => 'Borrado '.$what.'. Quedan '.count($presented['packages']).' paquetes.',
            'offer' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->description('Offer number ("2026-001"), words of its title, or its id.')->required(),
            'package' => $schema->string()->description('Package title, or its 1-based position in the offer (not its id).')->required(),
            'confirm' => $schema->boolean()->description('true only after the user confirmed the package read back by a first call without it.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
