<?php

declare(strict_types=1);

namespace App\Modules\Clients\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A client accepted or rejected an offer package. */
final class PackageDecidedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public bool $accepted,
        public string $packageTitle,
        public string $offerNumber,
        public int $offerId,
        public string $clientName,
        public string $price,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $verb = $this->accepted ? 'ha aceptado' : 'ha rechazado';

        return (new MailMessage)
            ->subject("{$this->clientName} {$verb} «{$this->packageTitle}»")
            ->view('emails.notification', [
                'heading' => $this->accepted ? 'Paquete aceptado' : 'Paquete rechazado',
                'intro' => "{$this->clientName} {$verb} el paquete «{$this->packageTitle}» ({$this->price} sin IVA) de la oferta {$this->offerNumber}.",
                'badge' => $this->offerNumber,
                'headline' => $this->packageTitle,
                'meta' => [],
                'statusFrom' => null,
                'statusTo' => null,
                'actionUrl' => url($this->accepted ? '/plan' : '/offers/'.$this->offerId),
                'actionText' => $this->accepted ? 'Ver el plan de desarrollo' : 'Ver la oferta',
                'footnote' => null,
            ]);
    }
}
