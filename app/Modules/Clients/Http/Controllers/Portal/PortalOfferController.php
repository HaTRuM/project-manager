<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers\Portal;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Support\Deck\DeckRenderer;
use App\Modules\Clients\Support\Deck\Decks;
use App\Modules\Clients\Support\PackageContents;
use App\Modules\Clients\Support\PortalScope;
use App\Modules\Clients\Support\StaffNotifier;
use App\Modules\Clients\Support\Toast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Offers as the client sees them: always from the frozen snapshot, so a
 * later edit on our side can never change what they accepted.
 */
final class PortalOfferController
{
    public function index(): Response
    {
        $offers = $this->offers()->with('packages:id,offer_id,status,price_cents')->orderByDesc('sent_at')->get();

        return Inertia::render('portal/Offers', [
            'offers' => $offers->map(fn (Offer $o) => [
                'number' => $o->number,
                'title' => $o->title,
                'sent_at' => $o->sent_at?->toIso8601String(),
                'valid_until' => $o->valid_until?->toDateString(),
                'open' => $o->isOpen(),
                'pending' => $o->packages->where('status', OfferPackage::PENDING)->count(),
                'accepted' => $o->packages->where('status', OfferPackage::ACCEPTED)->count(),
                'total_cents' => (int) $o->packages->sum('price_cents'),
            ])->values(),
        ]);
    }

    public function show(string $number): Response
    {
        $o = $this->offer($number);
        $o->load('packages.dependencies');

        $depIds = $o->packages->flatMap(fn (OfferPackage $p) => $p->snapshot['depends_on'] ?? [])->unique()->values();
        $deps = OfferPackage::query()->whereIn('id', $depIds)->get(['id', 'title', 'status'])->keyBy('id');

        $contents = new PackageContents($o);

        return Inertia::render('portal/Offer', [
            'deck_url' => Decks::shared($o) !== null ? route('portal.offer.deck', ['number' => $o->number], absolute: false) : null,
            'offer' => [
                'number' => $o->number,
                'title' => $o->title,
                'intro' => $o->intro,
                'vat_rate' => $o->vat_rate,
                'valid_until' => $o->valid_until?->toDateString(),
                'open' => $o->isOpen(),
                'packages' => $o->packages->map(function (OfferPackage $p) use ($deps, $contents): array {
                    $s = $p->snapshot ?? [];

                    return [
                        'id' => $p->id,
                        'title' => $s['title'] ?? $p->title,
                        'description' => $s['description'] ?? null,
                        'price_cents' => (int) ($s['price_cents'] ?? $p->price_cents),
                        'lead_time_days' => $s['lead_time_days'] ?? null,
                        'status' => $p->status,
                        'decided_at' => $p->decided_at?->toIso8601String(),
                        ...$contents->forClient($p),
                        'requires' => collect($s['depends_on'] ?? [])->map(fn ($id) => $deps->has($id)
                            ? ['id' => $id, 'title' => $deps[$id]->title, 'status' => $deps[$id]->status]
                            : null)->filter()->values(),
                    ];
                })->values(),
            ],
        ]);
    }

    /** The version of the presentation a teammate chose to show. */
    public function deck(string $number): HttpResponse
    {
        return DeckRenderer::respond(Decks::shared($this->offer($number)) ?? throw new NotFoundHttpException);
    }

    public function accept(Request $request, string $number, int $package): RedirectResponse
    {
        $p = $this->decide($request, $number, $package, OfferPackage::ACCEPTED);

        $missing = OfferPackage::query()
            ->whereIn('id', $p->snapshot['depends_on'] ?? [])
            ->where('status', '!=', OfferPackage::ACCEPTED)
            ->pluck('title');

        if ($missing->isEmpty()) {
            Toast::success("Has aceptado «{$p->title}».");
        } else {
            Toast::warning("Has aceptado «{$p->title}». Necesita antes: {$missing->implode(', ')}; no podremos empezarlo hasta tenerlo aceptado y terminado.");
        }

        return back();
    }

    public function reject(Request $request, string $number, int $package): RedirectResponse
    {
        $p = $this->decide($request, $number, $package, OfferPackage::REJECTED);

        Toast::success("Has rechazado «{$p->title}».");

        return back();
    }

    private function decide(Request $request, string $number, int $package, string $status): OfferPackage
    {
        $o = $this->offer($number);
        abort_unless($o->isOpen(), 409, 'Esta oferta ya no admite cambios.');

        $package = DB::transaction(function () use ($o, $package, $status, $request): OfferPackage {
            $p = OfferPackage::query()->where('offer_id', $o->id)->lockForUpdate()->find($package)
                ?? throw new NotFoundHttpException;
            abort_unless($p->status === OfferPackage::PENDING, 409, 'Este paquete ya tiene una decisión.');

            $p->update(['status' => $status, 'decided_at' => now(), 'decided_by_user_id' => $request->user()->id]);

            return $p;
        });
        app(StaffNotifier::class)->packageDecided($package, $o, PortalScope::client());

        return $package;
    }

    /** @return Builder<Offer> */
    private function offers()
    {
        $c = PortalScope::client();

        return Offer::query()->withoutGlobalScopes()
            ->where('workspace_id', $c->workspace_id)
            ->where('client_id', $c->id)
            ->where('status', Offer::SENT);
    }

    private function offer(string $number): Offer
    {
        return $this->offers()->where('number', $number)->first() ?? throw new NotFoundHttpException;
    }
}
