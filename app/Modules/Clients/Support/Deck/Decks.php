<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support\Deck;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferDeck;
use App\Modules\Clients\Models\OfferImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/** Saving, showing and hiding the presentation of an offer. */
final class Decks
{
    public const LAYOUTS = ['portada', 'normal', 'seccion'];

    public const MAX_SLIDES = 40;

    public const MAX_IMAGES = 20;

    public const MAX_IMAGE_KB = 2048;

    /** More than this doesn't fit on a slide at a readable size. */
    public const MAX_WORDS = 150;

    private const MAX_BYTES = 1_500_000;

    /** Versions kept besides the one the client sees. */
    private const KEEP = 15;

    public static function latest(Offer $offer): ?OfferDeck
    {
        return OfferDeck::query()->where('offer_id', $offer->id)->orderByDesc('version')->first();
    }

    /** The version the client sees; the offer itself must also be sent. */
    public static function shared(Offer $offer): ?OfferDeck
    {
        return OfferDeck::query()->where('offer_id', $offer->id)->whereNotNull('shared_at')->first();
    }

    /** @param  list<array{title: string, layout?: ?string, html: string}>  $slides */
    public static function save(Offer $offer, string $title, array $slides, ?string $css, ?int $byId): OfferDeck
    {
        $clean = [];
        foreach (array_values($slides) as $i => $s) {
            $clean[] = [
                'title' => trim($s['title']),
                'layout' => $s['layout'] ?? 'normal',
                'html' => DeckHtml::clean($s['html'], $i + 1),
            ];
        }
        foreach ($clean as $i => $s) {
            $html = (string) preg_replace('/<style\b.*?<\/style>/is', ' ', $s['html']);
            $text = strip_tags(str_replace('<', ' <', $html));
            $words = count(preg_split('/\s+/u', html_entity_decode($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
            if ($words > self::MAX_WORDS) {
                throw ValidationException::withMessages(['slides' => 'Diapositiva '.($i + 1).": tiene {$words} palabras y no cabe. Máximo ".self::MAX_WORDS.'; divídela en varias.']);
            }
        }
        $css = filled($css) ? DeckHtml::css((string) $css) : null;

        $all = implode("\n", array_column($clean, 'html'));
        if (strlen($all) + strlen((string) $css) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['slides' => 'La presentación pesa demasiado. Sube las imágenes a la oferta y usa {{imagen:ID}} en vez de pegarlas.']);
        }
        self::ensureTokens($offer, $all);

        return DB::transaction(function () use ($offer, $title, $clean, $css, $byId): OfferDeck {
            Offer::query()->withoutGlobalScopes()->whereKey($offer->id)->lockForUpdate()->first();
            $deck = OfferDeck::query()->create([
                'offer_id' => $offer->id,
                'version' => (int) OfferDeck::query()->where('offer_id', $offer->id)->max('version') + 1,
                'title' => $title,
                'slides' => $clean,
                'css' => $css,
                'created_by_user_id' => $byId,
            ]);
            OfferDeck::query()->where('offer_id', $offer->id)->whereNull('shared_at')
                ->where('version', '<=', $deck->version - self::KEEP)->delete();

            return $deck;
        });
    }

    /** Shows this version, and only this one, to the client. */
    public static function share(OfferDeck $deck, int $byId): void
    {
        self::ensureTokens($deck->offer, implode("\n", array_column($deck->slides, 'html')));
        DB::transaction(function () use ($deck, $byId): void {
            self::hide($deck->offer);
            $deck->update(['shared_at' => now(), 'shared_by_user_id' => $byId]);
        });
    }

    public static function hide(Offer $offer): void
    {
        OfferDeck::query()->where('offer_id', $offer->id)->whereNotNull('shared_at')
            ->update(['shared_at' => null, 'shared_by_user_id' => null]);
    }

    /** Where an agent uploads images, without any token, for half an hour. */
    public static function uploadUrl(Offer $offer, int $userId): string
    {
        return url(URL::temporarySignedRoute('offers.images', now()->addMinutes(30), ['offer' => $offer->id, 'user' => $userId], absolute: false));
    }

    public static function addImage(Offer $offer, UploadedFile $file, ?int $byId): OfferImage
    {
        // From the bytes, never from the name: no SVG, no HTML.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file->getRealPath()) ?: '';
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
            throw ValidationException::withMessages(['file' => 'Solo imágenes png, jpg, webp o gif.']);
        }
        if (OfferImage::query()->where('offer_id', $offer->id)->count() >= self::MAX_IMAGES) {
            throw ValidationException::withMessages(['file' => 'Una oferta admite como mucho '.self::MAX_IMAGES.' imágenes.']);
        }

        return OfferImage::query()->create([
            'offer_id' => $offer->id,
            'path' => $file->store("offers/{$offer->id}", 'local'),
            'mime' => $mime,
            'name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'size' => (int) $file->getSize(),
            'created_by_user_id' => $byId,
        ]);
    }

    /** @return array<string, mixed>|null for the team's offer page */
    public static function present(Offer $offer): ?array
    {
        $deck = self::latest($offer)?->load('creator:id,name,is_agent');
        if ($deck === null) {
            return null;
        }
        $shared = self::shared($offer);

        return [
            'id' => $deck->id,
            'version' => $deck->version,
            'title' => $deck->title,
            'slides' => count($deck->slides),
            'by' => $deck->creator?->name,
            'by_agent' => (bool) $deck->creator?->is_agent,
            'created_at' => $deck->created_at?->toIso8601String(),
            'url' => route('offers.deck', ['offer' => $offer->id, 'deck' => $deck->id], absolute: false),
            'shared_version' => $shared?->version,
            'shared_url' => $shared ? route('offers.deck', ['offer' => $offer->id, 'deck' => $shared->id], absolute: false) : null,
        ];
    }

    private static function ensureTokens(Offer $offer, string $html): void
    {
        $unknown = DeckTokens::unknown($offer, $html);
        if ($unknown !== []) {
            throw ValidationException::withMessages(['slides' => 'Estos marcadores no existen en la oferta '.$offer->number.': '
                .implode(', ', array_map(fn ($t) => '{{'.$t.'}}', $unknown)).'.']);
        }
    }
}
