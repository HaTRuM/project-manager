<?php

declare(strict_types=1);

namespace App\Modules\Clients\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * To the reporter of a ticket (verified identities only): a visible
 * answer from the team, or the ticket being resolved. Content is always
 * written by the team, so the form can't be used to send arbitrary mail.
 */
final class SupportTicketReplyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $title,
        public string $projectName,
        public ?string $reply,
        public bool $resolved,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->resolved ? "Resuelto: {$this->title}" : "Respuesta a tu consulta: {$this->title}")
            ->view('emails.notification', [
                'heading' => $this->resolved ? 'Hemos resuelto tu consulta' : 'Tienes una respuesta',
                'intro' => $this->reply !== null
                    ? Str::limit($this->reply, 2000)
                    : "Hemos dado por resuelta tu consulta sobre {$this->projectName}. Si el problema continúa, envíanos un nuevo ticket desde la aplicación.",
                'badge' => null,
                'headline' => $this->title,
                'meta' => [],
                'statusFrom' => null,
                'statusTo' => null,
                'actionUrl' => null,
                'actionText' => null,
                'footnote' => 'Has recibido este correo porque enviaste una consulta de soporte.',
            ]);
    }
}
