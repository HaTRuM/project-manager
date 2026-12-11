<?php

declare(strict_types=1);

namespace App\Modules\Clients\Mcp\Tools;

use App\Core\Mcp\ResolvesWorkspace;
use App\Modules\Clients\Support\Deck\Decks;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;

#[Description(
    'Save the presentation of an offer: HTML slides shown like a PowerPoint. READ offers-deck-get FIRST (it '
    .'has the guide). Pass all `slides`, or `position` with ONE slide to replace just that one. Each save is a '
    .'new version. The client does NOT see it: a person reviews it on the offer page and decides to show it. '
    .'Prices and lead times only through {{marks}}.'
)]
class OffersDeckSave extends Tool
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
        $v = Validator::make($request->all(), [
            'offer' => 'required|string|max:200',
            'title' => 'nullable|string|max:200',
            'css' => 'nullable|string|max:100000',
            'position' => 'nullable|integer|min:1',
            'slides' => ['required', 'array', 'min:1', 'max:'.Decks::MAX_SLIDES],
            'slides.*.title' => 'required|string|max:200',
            'slides.*.layout' => ['nullable', Rule::in(Decks::LAYOUTS)],
            'slides.*.html' => 'required|string',
        ]);
        if ($v->fails()) {
            return Response::error($v->errors()->first());
        }
        $data = $v->validated();
        [$offer, $error] = $this->resolveOffer($workspace, $data['offer']);
        if ($offer === null) {
            return Response::error((string) $error);
        }

        $last = Decks::latest($offer);
        $slides = array_values($data['slides']);
        if (isset($data['position'])) {
            $i = (int) $data['position'] - 1;
            if ($last === null || ! isset($last->slides[$i]) || count($slides) !== 1) {
                return Response::error('Para cambiar una sola diapositiva pasa `position` (de 1 a '.count($last?->slides ?? [])
                    .') y exactamente una en `slides`.');
            }
            $slides = array_replace($last->slides, [$i => $slides[0] + ['layout' => $last->slides[$i]['layout']]]);
        }

        try {
            $deck = Decks::save(
                $offer,
                $data['title'] ?? $last?->title ?? $offer->title,
                $slides,
                array_key_exists('css', $data) ? $data['css'] : $last?->css,
                auth()->id() !== null ? (int) auth()->id() : null,
            );
        } catch (ValidationException $e) {
            return $this->validationError($e);
        }

        $typed = collect($deck->slides)->filter(fn (array $s) => preg_match('/\d\s*(&nbsp;|\x{00A0})?(€|euros?\b)/iu', $s['html']) === 1)->keys()->map(fn (int $i) => $i + 1);

        return Response::json([
            'summary' => "Presentación de {$offer->number} guardada, versión {$deck->version}, ".count($deck->slides)
                .' diapositivas. El cliente no la ve hasta que una persona la enseñe desde la oferta.',
            'version' => $deck->version,
            'review_url' => url("/offers/{$offer->id}"),
            'warning' => $typed->isEmpty() ? null : 'Hay importes escritos a mano en la diapositiva '.$typed->implode(', ')
                .'. Si son precios de la oferta, usa {{paquete:N.precio}}, {{total}} o {{paquetes}}.',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'offer' => $schema->string()->required()->description('Offer number ("2026-001"), words of its title, or its id.'),
            'title' => $schema->string()->description('Title of the presentation. Defaults to the previous one, or the offer title.'),
            'slides' => $schema->array()->items($schema->object([
                'title' => $schema->string()->description('Short name of the slide, for navigation.')->required(),
                'layout' => $schema->string()->enum(Decks::LAYOUTS)->description('Default: normal.'),
                'html' => $schema->string()->description('Content of the slide. No scripts, forms or external files.')->required(),
            ]))->required(),
            'position' => $schema->integer()->description('Replace only this slide (1-based) of the latest version.'),
            'css' => $schema->string()->description('Extra CSS for the whole presentation. Omit to keep the previous one.'),
            'workspace_slug' => $schema->string(),
        ];
    }
}
