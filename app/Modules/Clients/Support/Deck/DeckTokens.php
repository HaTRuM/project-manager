<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support\Deck;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferImage;
use App\Modules\Clients\Models\OfferPackage;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * {{marks}} in a slide, filled from the offer each time it is shown: the
 * presentation can never quote a price the offer doesn't have.
 */
final class DeckTokens
{
    private const PATTERN = '/\{\{\s*([^{}]+?)\s*\}\}/u';

    /** @return list<string> marks that mean nothing for this offer */
    public static function unknown(Offer $offer, string $html): array
    {
        preg_match_all(self::PATTERN, $html, $m);

        return array_values(array_unique(array_filter($m[1], fn (string $t) => self::value($offer, $t, embed: false) === null)));
    }

    public static function fill(Offer $offer, string $html): string
    {
        return (string) preg_replace_callback(self::PATTERN, fn (array $m) => self::value($offer, $m[1], embed: true) ?? '—', $html);
    }

    private static function value(Offer $offer, string $token, bool $embed): ?string
    {
        $offer->loadMissing(['packages', 'client' => fn ($q) => $q->withoutGlobalScopes()]);
        $packages = self::packages($offer);
        $net = (int) $packages->sum('price_cents');

        if (preg_match('/^paquete:(\d+)\.(titulo|descripcion|precio|plazo)$/', $token, $m) === 1) {
            /** @var OfferPackage|null $p */
            $p = $packages->get((int) $m[1] - 1);

            return $p === null ? null : match ($m[2]) {
                'titulo' => e($p->title),
                'descripcion' => e((string) $p->description),
                'precio' => self::euros($p->price_cents),
                'plazo' => $p->lead_time_days ? self::days($p->lead_time_days) : 'por acordar',
            };
        }
        if (preg_match('/^imagen:(\d+)$/', $token, $m) === 1) {
            $image = OfferImage::query()->where('offer_id', $offer->id)->find((int) $m[1]);
            if ($image === null) {
                return null;
            }

            return $embed ? "data:{$image->mime};base64,".base64_encode((string) Storage::disk('local')->get($image->path)) : 'ok';
        }

        return match ($token) {
            'cliente' => e((string) $offer->client?->displayName()),
            'oferta.numero' => e($offer->number),
            'oferta.titulo' => e($offer->title),
            'validez' => $offer->valid_until === null ? 'sin fecha de caducidad'
                : 'válida hasta el '.$offer->valid_until->locale('es')->isoFormat('D [de] MMMM [de] YYYY'),
            'iva' => $offer->vat_rate.' %',
            'total' => self::euros($net),
            'total_iva' => self::euros($net + (int) $packages->sum(fn (OfferPackage $p) => $p->vatCents($offer->vat_rate))),
            'paquetes' => self::table($packages, $net),
            default => null,
        };
    }

    /**
     * Once sent, what was frozen on sending: the same the client reads and
     * accepts on the offer page.
     *
     * @return Collection<int, OfferPackage>
     */
    private static function packages(Offer $offer): Collection
    {
        return $offer->packages->values()->map(function (OfferPackage $p) use ($offer): OfferPackage {
            $frozen = $offer->isDraft() ? [] : array_intersect_key($p->snapshot ?? [], array_flip(['title', 'description', 'price_cents', 'lead_time_days']));

            return $frozen === [] ? $p : (clone $p)->forceFill($frozen);
        });
    }

    /** @param  Collection<int, OfferPackage>  $packages */
    private static function table(Collection $packages, int $net): string
    {
        $rows = $packages->map(fn (OfferPackage $p): string => '<tr><td>'.e($p->title).'</td><td>'
            .($p->lead_time_days ? self::days($p->lead_time_days) : '').'</td><td class="num">'.self::euros($p->price_cents).'</td></tr>')->implode('');

        return '<table class="paquetes"><thead><tr><th>Paquete</th><th>Plazo</th><th class="num">Precio sin IVA</th></tr></thead><tbody>'
            .$rows.'</tbody><tfoot><tr><td>Total</td><td></td><td class="num">'.self::euros($net).'</td></tr></tfoot></table>';
    }

    private static function days(int $n): string
    {
        return $n === 1 ? '1 día' : "{$n} días";
    }

    private static function euros(int $cents): string
    {
        return number_format($cents / 100, $cents % 100 === 0 ? 0 : 2, ',', '.')."\u{00A0}€";
    }
}
