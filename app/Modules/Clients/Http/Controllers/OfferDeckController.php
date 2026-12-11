<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferDeck;
use App\Modules\Clients\Support\Deck\DeckRenderer;
use App\Modules\Clients\Support\Deck\Decks;
use App\Modules\Clients\Support\StaffAccess;
use App\Modules\Clients\Support\Toast;
use App\Modules\Workspaces\Models\WorkspaceMember;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The presentation of an offer, on the team's side. */
final class OfferDeckController
{
    public function show(int $offer, int $deck): Response
    {
        return DeckRenderer::respond($this->deck($offer, $deck));
    }

    public function share(Request $request, int $offer, int $deck): RedirectResponse
    {
        $d = $this->deck($offer, $deck);
        StaffAccess::ensureCanManage(StaffAccess::workspace());
        Decks::share($d, (int) $request->user()->id);
        Toast::success($d->offer->isDraft()
            ? "El cliente verá la versión {$d->version} cuando envíes la oferta."
            : "El cliente ya ve la versión {$d->version} en su portal.");

        return back();
    }

    public function hide(int $offer): RedirectResponse
    {
        $ws = StaffAccess::workspace();
        $o = OfferController::find($ws, $offer);
        StaffAccess::ensureCanManage($ws);
        Decks::hide($o);
        Toast::success('El cliente ya no ve la presentación.');

        return back();
    }

    /** Bearer token: agents upload the images they use in the slides. */
    public function image(Request $request, int $offer): JsonResponse
    {
        $o = Offer::query()->withoutGlobalScopes()->find($offer);
        abort_if($o === null || ! WorkspaceMember::query()->where('workspace_id', $o->workspace_id)
            ->where('user_id', $request->user()->id)->whereIn('role', ['owner', 'admin', 'member'])->exists(), 404);
        $request->validate(['file' => ['required', 'file', 'max:'.Decks::MAX_IMAGE_KB]]);
        $image = Decks::addImage($o, $request->file('file'), (int) $request->user()->id);

        return response()->json(['id' => $image->id, 'use' => '<img src="{{imagen:'.$image->id.'}}" alt="">'], 201);
    }

    private function deck(int $offer, int $deck): OfferDeck
    {
        $o = OfferController::find(StaffAccess::workspace(), $offer);

        return OfferDeck::query()->where('offer_id', $o->id)->findOrFail($deck);
    }
}
