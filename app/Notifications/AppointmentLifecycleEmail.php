<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class AppointmentLifecycleEmail extends Notification
{
    /** @param array<string, string> $facts */
    private function __construct(
        private readonly string $heading,
        private readonly string $intro,
        private readonly array $facts,
        private readonly ?string $actionText,
        private readonly ?string $managementUrl,
        private readonly ?string $note,
    ) {}

    /** @param array<string, string> $facts */
    public static function reminder(string $shopName, array $facts, string $managementUrl): self
    {
        return new self('Tu cita es mañana', 'Te esperamos en '.$shopName.'.', $facts, 'Ver mi cita', $managementUrl, null);
    }

    /** @param array<string, string> $facts */
    public static function rescheduled(string $shopName, array $facts, string $managementUrl): self
    {
        return new self('Tu cita tiene un nuevo horario', 'Actualizamos el horario de tu cita en '.$shopName.'.', $facts, 'Ver el nuevo horario', $managementUrl, null);
    }

    /** @param array<string, string> $facts */
    public static function cancelled(string $shopName, array $facts): self
    {
        return new self('Tu cita fue cancelada', 'La cita de '.$shopName.' indicada abajo ya no está activa.', $facts, null, null, 'No necesitas hacer nada.');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject($this->heading)
            ->line($this->intro)
            ->markdown('notifications::email', [
                'heading' => $this->heading,
                'facts' => $this->facts,
                'note' => $this->note,
            ]);

        if ($this->actionText !== null && $this->managementUrl !== null) {
            $mail->action($this->actionText, $this->managementUrl);
        }

        return $mail;
    }
}
