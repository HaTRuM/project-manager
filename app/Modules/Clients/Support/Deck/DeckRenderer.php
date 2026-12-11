<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support\Deck;

use App\Core\Theme\Theme;
use App\Modules\Clients\Models\OfferDeck;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** The presentation as a page of its own: slides plus the player around them. */
final class DeckRenderer
{
    public static function respond(OfferDeck $deck): Response
    {
        $nonce = Str::random(32);
        $offer = $deck->offer;
        $colors = Theme::colors()['light'];

        $html = view('decks.show', [
            'title' => $deck->title,
            'nonce' => $nonce,
            'colors' => $colors,
            'onAccent' => Theme::readableOn($colors['accent'], $colors),
            'font' => base64_encode((string) file_get_contents(resource_path('decks/geist.woff2'))),
            'css' => $deck->css,
            'slides' => array_map(fn (array $s): array => ['html' => DeckTokens::fill($offer, $s['html'])] + $s, $deck->slides),
        ])->render();

        return response($html, 200, self::headers($nonce));
    }

    /**
     * Opaque origin, only the player's own script, nothing loaded from or
     * sent outside. allow-modals is for "Guardar en PDF" (print dialog).
     *
     * @return array<string, string>
     */
    private static function headers(string $nonce): array
    {
        return [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => 'sandbox allow-scripts allow-popups allow-popups-to-escape-sandbox allow-modals; '
                ."default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'unsafe-inline'; img-src data:; font-src data:; "
                ."base-uri 'none'; form-action 'none'; frame-ancestors 'self'",
        ];
    }
}
