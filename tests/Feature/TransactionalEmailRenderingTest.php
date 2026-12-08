<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\AppointmentLifecycleEmail;
use App\Notifications\CustomerAccountEmailCode;
use App\Notifications\GuestBookingEmailCode;
use App\Notifications\PublicBookingConfirmed;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Mail\Markdown;
use Tests\TestCase;

class TransactionalEmailRenderingTest extends TestCase
{
    public function test_guest_booking_code_renders_as_contiguous_escaped_text_in_html_and_plain_text(): void
    {
        $notification = new GuestBookingEmailCode('123456', '<script>Shop</script>', 10);
        $message = $notification->toMail((object) []);
        $html = (string) $message->render();
        $text = (string) app(Markdown::class)->renderText($message->markdown, $message->data());

        $this->assertStringContainsString('123456', $html);
        $this->assertStringContainsString('123456', $text);
        $this->assertStringContainsString('&lt;script&gt;Shop&lt;/script&gt;', $html);
        $this->assertStringNotContainsString('<script>Shop</script>', $html);
        $this->assertStringContainsString('10 minutos', $html);
        $this->assertStringContainsString('10 minutos', $text);
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('Verifica tu correo', $html);
        $this->assertStringContainsString('barvel-envelope { background-color: transparent !important; }', $html);
        $this->assertStringContainsString('images/logo.png', $html);
        $this->assertStringContainsString('barvel-wordmark-dark', $html);
        $this->assertStringContainsString('Usa el siguiente código para continuar con tu reserva en <script>Shop</script>.', $text);
        $this->assertStringNotContainsString('border-bottom: 3px solid', $html);
        $this->assertLessThan(strpos($html, '123456'), strpos($html, 'Usa el siguiente código'));
        $this->assertLessThan(strpos($html, 'Vence en 10 minutos.'), strpos($html, '123456'));
        $this->assertLessThan(strpos($html, '¿No solicitaste esta reserva?'), strpos($html, 'Vence en 10 minutos.'));
        $this->assertLessThan(strpos($html, 'Barvel · Gestión de barberías'), strpos($html, 'Puedes ignorar este correo.'));
        $this->assertStringNotContainsString('123456', $message->subject);
    }

    public function test_customer_code_renders_shop_name_as_escaped_text(): void
    {
        $message = (new CustomerAccountEmailCode('654321', '<img src=x onerror=alert(1)>'))->toMail((object) []);
        $html = (string) $message->render();
        $text = (string) app(Markdown::class)->renderText($message->markdown, $message->data());

        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $html);
        $this->assertStringContainsString('<img src=x onerror=alert(1)>', $text);
        $this->assertStringContainsString('654321', $text);
    }

    public function test_laravel_auth_notifications_render_spanish_subjects_and_preserve_the_generated_links(): void
    {
        app()->setLocale('es');
        $user = User::factory()->make(['id' => 42, 'email' => 'ana@example.test']);

        foreach ([
            'Restablece tu contraseña' => new ResetPassword('demo-token'),
            'Verifica tu correo electrónico' => new VerifyEmail,
        ] as $subject => $notification) {
            $message = $notification->toMail($user);
            $text = (string) app(Markdown::class)->renderText($message->markdown, $message->data());

            $this->assertSame($subject, $message->subject);
            $this->assertStringContainsString($subject, (string) $message->render());
            $this->assertStringContainsString($message->actionUrl, $text);
        }
    }

    public function test_booking_confirmation_renders_the_management_link_in_both_formats_in_spanish(): void
    {
        app()->setLocale('es');
        $managementUrl = 'https://barvel.example.test/cita/gestion?token=private-token';
        $message = (new PublicBookingConfirmed('Barbería Central', [
            'name' => 'Ana',
            'service' => 'Corte',
            'barber' => 'Luis',
            'starts_at' => '2026-07-20T10:00',
            'timezone' => 'America/Mexico_City',
            'duration' => 30,
            'price' => '$20',
        ], $managementUrl))->toMail((object) []);
        $html = (string) $message->render();
        $text = (string) app(Markdown::class)->renderText($message->markdown, $message->data());

        $this->assertStringContainsString('Tu cita en Barbería Central está confirmada', $message->subject);
        $this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $html);
        $this->assertStringContainsString('max-width: 600px', $html);
        $this->assertStringContainsString('images/barvel-mail-logo.png', $html);
        $this->assertStringContainsString('<h1', $html);
        $this->assertStringContainsString('href="'.$managementUrl.'"', $html);
        $this->assertLessThan(strpos($html, 'Para consultas o cambios'), strpos($html, 'href="'.$managementUrl.'"'));
        $this->assertStringContainsString($managementUrl, $text);
        $this->assertStringContainsString('Barvel · Gestión de barberías', $html);
        $this->assertStringContainsString('Duración: 30 minutos', $text);

        foreach ([
            [AppointmentLifecycleEmail::reminder('Barbería Central', ['Fecha y hora' => 'Mañana, 10:00'], $managementUrl), 'Tu cita es mañana'],
            [AppointmentLifecycleEmail::rescheduled('Barbería Central', ['Nuevo horario' => 'Mañana, 10:00', 'Horario anterior' => 'Hoy, 16:00'], $managementUrl), 'Tu cita tiene un nuevo horario'],
            [AppointmentLifecycleEmail::cancelled('Barbería Central', ['Fecha y hora' => 'Mañana, 10:00']), 'Tu cita fue cancelada'],
        ] as [$notification, $heading]) {
            $lifecycleMail = $notification->toMail((object) []);
            $lifecycleHtml = (string) $lifecycleMail->render();
            $lifecycleText = (string) app(Markdown::class)->renderText($lifecycleMail->markdown, $lifecycleMail->data());

            $this->assertStringContainsString($heading, $lifecycleHtml);
            $this->assertSame(1, substr_count($lifecycleHtml, 'Barbería Central'));
            $this->assertSame(1, substr_count($lifecycleText, 'Barbería Central'));
            $this->assertStringContainsString('Mañana, 10:00', $lifecycleText);
        }
    }
}
