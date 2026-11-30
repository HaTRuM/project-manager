<?php

declare(strict_types=1);

namespace App\Modules\Clients\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class OfferSentNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $number, public string $title) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Nueva oferta {$this->number}: {$this->title}")
            ->view('emails.notification', [
                'heading' => 'Tienes una oferta nueva',
                'intro' => 'Revisa cada paquete y acepta los que quieras. Puedes aceptarlos por separado.',
                'badge' => $this->number,
                'headline' => $this->title,
                'meta' => [],
                'statusFrom' => null,
                'statusTo' => null,
                'actionUrl' => url('/portal/ofertas/'.$this->number),
                'actionText' => 'Ver la oferta',
                'footnote' => null,
            ]);
    }
}
