<?php

declare(strict_types=1);

namespace App\Modules\Clients\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Invites a client contact to the portal. The plain token only lives in
 * this mail; the database keeps its sha256.
 */
final class ClientInvitationNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $token,
        public string $clientName,
        public string $workspaceName,
        public string $inviterName,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $by = $this->inviterName !== '' ? "{$this->inviterName} ({$this->workspaceName})" : $this->workspaceName;

        return (new MailMessage)
            ->subject("Acceso al portal de proyectos de {$this->workspaceName}")
            ->view('emails.notification', [
                'heading' => 'Tu acceso al portal de proyectos',
                'intro' => "{$by} te da acceso al portal de {$this->clientName}: podrás seguir el backlog y los sprints de tus proyectos y dejar comentarios.",
                'badge' => null,
                'headline' => $this->clientName,
                'meta' => [
                    ['label' => 'Caduca', 'value' => now()->addDays(7)->format('d/m/Y')],
                ],
                'statusFrom' => null,
                'statusTo' => null,
                'actionUrl' => url('/portal/invitacion/'.$this->token),
                'actionText' => 'Crear mi acceso',
                'footnote' => 'Si no esperabas este correo, puedes ignorarlo.',
            ]);
    }
}
