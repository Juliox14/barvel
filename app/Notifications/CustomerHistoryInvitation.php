<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class CustomerHistoryInvitation extends Notification
{
    public function __construct(
        #[\SensitiveParameter] public string $invitationUrl,
        public string $barbershopName,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Tu invitación a '.$this->barbershopName.' en '.config('app.name'))
            ->line($this->barbershopName.' te invitó a vincular tus citas anteriores con tu cuenta de Barvel. Usa este mismo correo para crear una cuenta o iniciar sesión.')
            ->line('El enlace es personal, se puede usar una sola vez y vence en 48 horas.')
            ->markdown('notifications::email', ['heading' => 'Vincula tu historial de citas'])
            ->action('Vincular mi historial', $this->invitationUrl);
    }
}
