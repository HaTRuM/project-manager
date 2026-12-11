<?php

declare(strict_types=1);

namespace App\Modules\Clients\Support;

use App\Models\User;
use App\Modules\Clients\Models\Offer;
use App\Modules\Clients\Models\OfferPackage;
use App\Modules\Clients\Notifications\OfferSentNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Sends a draft: validates it, freezes each package into a snapshot (what
 * the client is accepting) and mails the client's active contacts.
 */
final class OfferSender
{
    /** @return int Number of client contacts that were notified. */
    public function send(Offer $offer): int
    {
        $offer->loadMissing('packages.issues', 'packages.dependencies');

        $this->assertSendable($offer);

        $contents = new PackageContents($offer);
        DB::transaction(function () use ($offer, $contents): void {
            foreach ($offer->packages as $p) {
                $p->update(['snapshot' => [
                    'title' => $p->title,
                    'description' => $p->description,
                    'price_cents' => $p->price_cents,
                    'vat_rate' => $offer->vat_rate,
                    'lead_time_days' => $p->lead_time_days,
                    'issues' => $p->issues->map(fn ($i) => ['id' => $i->id, 'identifier' => $i->identifier(), 'title' => $i->title])->values()->all(),
                    'depends_on' => $p->dependencies->pluck('id')->all(),
                    ...$contents->freeze($p),
                ]]);
            }
            $offer->update(['status' => Offer::SENT, 'sent_at' => now()]);
        });

        $contacts = $this->recipients($offer);
        Notification::send($contacts, new OfferSentNotification($offer->number, $offer->title));

        return $contacts->count();
    }

    /**
     * The client's active portal contacts: who gets the email.
     *
     * @return Collection<int, User>
     */
    public function recipients(Offer $offer): Collection
    {
        return User::query()->where('client_id', $offer->client_id)->whereNull('disabled_at')->orderBy('id')->get();
    }

    /**
     * Throws a ValidationException when the draft cannot be sent yet:
     * no packages, a package without tasks, or a dependency on an unsent offer.
     */
    public function assertSendable(Offer $offer): void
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

        // A dependency must be visible to the client and stable: either in
        // this offer or in one already sent (never a draft that can change).
        $draftDeps = $offer->packages->flatMap->dependencies
            ->filter(fn (OfferPackage $d) => $d->offer_id !== $offer->id)
            ->filter(fn (OfferPackage $d) => Offer::query()->withoutGlobalScopes()->whereKey($d->offer_id)->value('status') !== Offer::SENT)
            ->pluck('title')->unique();
        if ($draftDeps->isNotEmpty()) {
            throw ValidationException::withMessages([
                'offer' => 'Algún paquete depende de otra oferta que aún no se ha enviado: '.$draftDeps->implode(', ').'. Envíala antes o quita la dependencia.',
            ]);
        }
    }
}
