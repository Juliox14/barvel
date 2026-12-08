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
            ->greeting('Hola')
            ->line('Ingresa este código para verificar el correo de tu cuenta de Barvel.')
            ->line('Si no solicitaste esta verificación, puedes ignorar este mensaje.')
            ->markdown('notifications::email', [
                'barbershopName' => $this->barbershopName,
                'otp' => $this->code,
                'expirationMinutes' => 10,
            ]);
    }
}
