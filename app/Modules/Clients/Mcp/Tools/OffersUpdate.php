<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\OfferEditor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Change a DRAFT offer\'s header: title, intro, vat_rate (percentage) or valid_until (YYYY-MM-DD; '
    .'empty string clears it). Only the fields you pass change. A sent offer is frozen and is refused. '
    .'`offer` is its number ("2026-001"), words of its title, or its id (several matches are an error that '
    .'lists them). Packages are edited with offers-packages-*. Returns the offer and a Spanish `summary`.'
)]
class OffersUpdate extends Tool
{
    use ResolvesWorkspace;
    use WritesOffers;

    private const FIELDS = ['title', 'intro', 'vat_rate', 'valid_until'];

    public function handle(Request $request): Response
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

        $given = array_intersect_key($request->all(), array_flip(self::FIELDS));
        if ($given === []) {
            return Response::error('No hay nada que cambiar: pasa title, intro, vat_rate o valid_until.');
        }

        $input = [
            'title' => $offer->title,
            'intro' => $offer->intro,
            'vat_rate' => $offer->vat_rate,
            'valid_until' => $offer->valid_until?->toDateString(),
        ];
        foreach ($given as $field => $value) {
            $input[$field] = $value === '' ? null : $value;
        }

        $validator = Validator::make($input, OfferEditor::updateRules(), [], OfferEditor::attributeNames());
        if ($validator->fails()) {
            return Response::error($validator->errors()->first());
        }

        $offer->update($validator->validated());
        $presented = $this->presentOffer($offer);

        return Response::json([
            'summary' => "Presupuesto {$presented['number']} «{$presented['title']}» actualizado ("
                .implode(', ', array_keys($given)).').',
            'offer' => $presented,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->description('Offer number ("2026-001"), words of its title, or its id.')->required(),
            'title' => $schema->string(),
            'intro' => $schema->string()->description('Introductory text the client reads (markdown).'),
            'vat_rate' => $schema->integer()->description('VAT percentage, 0–100.'),
            'valid_until' => $schema->string()->description('YYYY-MM-DD, or "" to remove the deadline.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
