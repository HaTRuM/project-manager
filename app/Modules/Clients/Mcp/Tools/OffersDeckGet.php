<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Models\OfferImage;
use App\Modules\Clients\Support\Deck\DeckGuide;
use App\Modules\Clients\Support\Deck\Decks;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'The presentation (HTML slides, like a PowerPoint) of an offer, and HOW TO WRITE ONE: call it before '
    .'offers-deck-save. Returns the guide (layouts, classes, {{marks}} for prices, images), the offer facts, '
    .'the latest version\'s slides if there is one, and how to upload images.'
)]
class OffersDeckGet extends Tool
{
    use ResolvesWorkspace;
    use WritesOffers;

    public function handle(Request $request): Response
    {
        $workspace = $this->bindWorkspace($request->get('workspace_slug'));
        if ($workspace === null) {
            return Response::error($this->workspaceError());
        }
        if (($refusal = $this->roleRefusal($workspace)) !== null) {
            return Response::error($refusal);
        }
        [$offer, $error] = $this->resolveOffer($workspace, (string) $request->get('offer'));
        if ($offer === null) {
            return Response::error((string) $error);
        }

        $deck = Decks::latest($offer);
        $upload = route('offers.images', ['offer' => $offer->id]);

        return Response::json([
            'summary' => $deck === null ? "La oferta {$offer->number} todavía no tiene presentación."
                : "Presentación de {$offer->number}, versión {$deck->version}, ".count($deck->slides).' diapositivas.',
            'guide' => DeckGuide::TEXT,
            'offer' => $this->presentOffer($offer),
            'deck' => $deck === null ? null : [
                'version' => $deck->version,
                'title' => $deck->title,
                'css' => $deck->css,
                'slides' => $deck->slides,
                'shown_to_client' => Decks::shared($offer)?->version,
            ],
            'images' => OfferImage::query()->where('offer_id', $offer->id)->orderBy('id')->get()
                ->map(fn (OfferImage $i): array => ['mark' => '{{imagen:'.$i->id.'}}', 'name' => $i->name])->all(),
            'upload' => [
                'url' => $upload,
                'how' => 'POST multipart, campo `file` (png, jpg, webp o gif, hasta 2 MB), con tu mismo token. Devuelve el id.',
                'curl' => 'curl -fsS -H "Authorization: Bearer $AIMS_TOKEN" -F file=@captura.png '.$upload,
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->required()->description('Offer number ("2026-001"), words of its title, or its id.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
