<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class GuestBookingEmailCode extends Notification
{
    public function __construct(
        #[\SensitiveParameter] public readonly string $code,
        public readonly ?string $barbershopName = null,
        public readonly int $expirationMinutes = 10,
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
            ->subject('Verifica tu correo para reservar en '.config('app.name'))
            ->greeting('Hola')
            ->line('Ingresa este código para verificar tu correo electrónico.')
            ->line('Si no solicitaste una reserva, puedes ignorar este mensaje.')
            ->markdown('notifications::email', [
                'barbershopName' => $this->barbershopName,
                'otp' => $this->code,
                'expirationMinutes' => $this->expirationMinutes,
            ]);
    }
}
