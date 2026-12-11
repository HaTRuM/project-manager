<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Controllers;

use App\Models\User;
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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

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

    /** Signed link (Decks::uploadUrl): the signature says who it was given to. */
    public function image(Request $request, int $offer): JsonResponse
    {
        $o = Offer::query()->withoutGlobalScopes()->findOrFail($offer);
        $user = User::query()->whereNull('client_id')->whereNull('disabled_at')->findOrFail($request->integer('user'));
        // The link outlives a change of role: check again.
        abort_unless(WorkspaceMember::query()->where('workspace_id', $o->workspace_id)
            ->where('user_id', $user->id)->whereIn('role', ['owner', 'admin', 'member'])->exists(), 404);
        $v = Validator::make($request->all(), ['file' => ['required', 'file', 'max:'.Decks::MAX_IMAGE_KB]]);
        if ($v->fails()) {
            return response()->json(['message' => $v->errors()->first()], 422);
        }
        try {
            $image = Decks::addImage($o, $request->file('file'), $user->id);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->validator->errors()->first()], 422);
        }

        return response()->json(['id' => $image->id, 'use' => '<img src="{{imagen:'.$image->id.'}}" alt="">'], 201);
    }

    private function deck(int $offer, int $deck): OfferDeck
    {
        $o = OfferController::find(StaffAccess::workspace(), $offer);

        return OfferDeck::query()->where('offer_id', $o->id)->findOrFail($deck);
    }
}
