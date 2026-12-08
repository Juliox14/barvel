<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class CustomerAccountEmailCode extends Notification
{
    public function __construct(
        #[\SensitiveParameter] public readonly string $code,
        public readonly string $barbershopName,
    ) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Verifica tu correo para '.$this->barbershopName)
            ->line('Usa el siguiente código para verificar el correo de tu cuenta en')
            ->markdown('notifications::email', [
                'barbershopName' => $this->barbershopName,
                'otp' => $this->code,
                'expirationMinutes' => 10,
                'heading' => 'Verifica tu correo',
                'securityNotice' => '¿No solicitaste esta verificación?',
            ]);
    }
}
