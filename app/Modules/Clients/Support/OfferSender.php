<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Models\User;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Notifications\OfferSentNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Sends a draft: validates it, freezes each package into a snapshot (what
 * the client is accepting) and mails the client's active contacts.
 */
final class OfferSender
{
    public function send(Offer $offer): void
    {
        $offer->loadMissing('packages.issues', 'packages.dependencies');

        if ($offer->packages->isEmpty()) {
            throw ValidationException::withMessages(['offer' => 'Añade al menos un paquete antes de enviar la oferta.']);
        }
        $empty = $offer->packages->filter(fn (OfferPackage $p) => $p->issues->isEmpty());
        if ($empty->isNotEmpty()) {
            throw ValidationException::withMessages([
                'offer' => 'Estos paquetes no tienen tareas: '.$empty->pluck('title')->implode(', ').'.',
            ]);
        }

        DB::transaction(function () use ($offer): void {
            foreach ($offer->packages as $p) {
                $p->update(['snapshot' => [
                    'title' => $p->title,
                    'description' => $p->description,
                    'price_cents' => $p->price_cents,
                    'vat_rate' => $offer->vat_rate,
                    'lead_time_days' => $p->lead_time_days,
                    'issues' => $p->issues->map(fn ($i) => ['id' => $i->id, 'identifier' => $i->identifier(), 'title' => $i->title])->values()->all(),
                    'depends_on' => $p->dependencies->pluck('id')->all(),
                ]]);
            }
            $offer->update(['status' => Offer::SENT, 'sent_at' => now()]);
        });

        $contacts = User::query()->where('client_id', $offer->client_id)->whereNull('disabled_at')->get();
        Notification::send($contacts, new OfferSentNotification($offer->number, $offer->title));
    }
}
