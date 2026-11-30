<?php

declare(strict_types=1);

namespace App\Modules\Clients\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class SupportTicketReceivedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public string $identifier, public string $title, public string $projectName) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject("Nuevo ticket de soporte: {$this->identifier}")
            ->view('emails.notification', [
                'heading' => 'Nuevo ticket de soporte',
                'intro' => "Ha llegado un ticket al proyecto «{$this->projectName}». Está en «Por revisar».",
                'badge' => $this->identifier,
                'headline' => $this->title,
                'meta' => [],
                'statusFrom' => null,
                'statusTo' => null,
                'actionUrl' => url('/issues/'.$this->identifier),
                'actionText' => 'Revisar el ticket',
                'footnote' => null,
            ]);
    }
}
