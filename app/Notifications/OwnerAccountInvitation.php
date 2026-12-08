<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OwnerAccountInvitation extends Notification
{
    public function __construct(
        #[\SensitiveParameter] public string $token,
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
        $setupUrl = route('owner-invitations.accept', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ]);

        return (new MailMessage)
            ->subject('Invitación para administrar '.$this->barbershopName.' en '.config('app.name'))
            ->line('Te invitaron a administrar '.$this->barbershopName.'. Configura tu contraseña y verifica tu correo para activar tu acceso.')
            ->markdown('notifications::email', ['heading' => 'Administra tu barbería en Barvel'])
            ->action('Configurar contraseña', $setupUrl)
            ->line('Este enlace es personal, se puede usar una sola vez y vence en '.config('auth.passwords.'.config('auth.defaults.passwords').'.expire').' minutos.');
    }
}
