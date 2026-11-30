<?php

declare(strict_types=1);

namespace App\Modules\Clients\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Str;

/** A client contact commented on a task from the portal. */
final class ClientCommentedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $identifier,
        public string $taskTitle,
        public string $clientName,
        public string $authorName,
        public string $body,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("{$this->clientName} ha comentado en {$this->identifier}")
            ->view('emails.notification', [
                'heading' => 'Comentario del cliente',
                'intro' => "{$this->authorName} ({$this->clientName}) ha escrito: «".Str::limit($this->body, 400).'»',
                'badge' => $this->identifier,
                'headline' => $this->taskTitle,
                'meta' => [],
                'statusFrom' => null,
                'statusTo' => null,
                'actionUrl' => url('/issues/'.$this->identifier),
                'actionText' => 'Ver la tarea',
                'footnote' => 'Recuerda marcar tu respuesta como «Visible para el cliente» si quieres que la lea.',
            ]);
    }
}
