<?php

namespace App\Jobs;

use App\Models\Appointment;
use App\Models\AppointmentGoogleCalendarEvent;
use App\Models\BarberGoogleCalendarConnection;
use App\Support\GoogleCalendarClient;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class SyncAppointmentToGoogleCalendar implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 8;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60, 180, 300];

    public function __construct(public int $mappingId) {}

    public function handle(GoogleCalendarClient $client): void
    {
        $initialMapping = AppointmentGoogleCalendarEvent::query()->find($this->mappingId);
        if ($initialMapping === null) {
            return;
        }

        Cache::lock('google-calendar-connection-'.$initialMapping->connection_id, 60)->block(10, function () use ($client): void {
            $mapping = AppointmentGoogleCalendarEvent::query()->with(['appointment.barbershop', 'appointment.service', 'appointment.barber', 'appointment.customer', 'connection'])->find($this->mappingId);
            $connection = $mapping?->connection;
            if ($mapping === null || $mapping->sync_status === AppointmentGoogleCalendarEvent::STATUS_SYNCED
                || $connection === null || $connection->connected_at === null
                || $connection->google_calendar_id !== $mapping->google_calendar_id) {
                return;
            }
            $appointment = $mapping->appointment;
            if ($appointment === null
                || $appointment->barber_id !== $connection->barber_id
                || $appointment->barber?->barbershop_id !== $appointment->barbershop_id
                || $appointment->service?->barbershop_id !== $appointment->barbershop_id
                || ($appointment->customer !== null && $appointment->customer->barbershop_id !== $appointment->barbershop_id)) {
                return;
            }
            $desiredVersion = (int) $mapping->desired_version;
            $accessToken = $this->accessToken($connection, $client);
            if ($accessToken === null) {
                return;
            }

            if ($appointment->status === Appointment::STATUS_CANCELLED) {
                $this->deleteMappedEvent($mapping, $desiredVersion, $connection, $accessToken, $client);

                return;
            }
            if ($appointment->status !== Appointment::STATUS_SCHEDULED
                || $appointment->getRawOriginal('starts_at') <= now($appointment->barbershop->timezone)->format('Y-m-d H:i:s')) {
                $this->completeMapping($mapping, $desiredVersion, [
                    'sync_status' => AppointmentGoogleCalendarEvent::STATUS_SYNCED,
                    'last_error' => null,
                    'last_synced_at' => now(),
                ]);

                return;
            }

            $currentCustomerEmail = $this->customerEmail($appointment);
            $customerEmail = $connection->send_customer_invitations ? $currentCustomerEmail : null;
            $details = $this->eventPayload($appointment);
            $event = $this->withGuestFingerprint($details, $customerEmail === null ? '' : hash('sha256', $customerEmail));
            if ($customerEmail !== null) {
                $event['attendees'] = [['email' => $customerEmail, 'responseStatus' => 'needsAction']];
            }
            $eventId = $this->ensureEventId($mapping, $desiredVersion);
            if ($eventId === null || ! $this->versionIsCurrent($mapping, $desiredVersion)) {
                return;
            }

            $response = $client->insertEvent($accessToken, $mapping->google_calendar_id, $eventId, $event, $customerEmail !== null);
            $recreate = false;
            if ($response->status() === 409) {
                $response = $client->getEvent($accessToken, $mapping->google_calendar_id, $eventId);
                $recreate = $response->successful() && $response->json('status') === 'cancelled';
                if ($response->successful() && ! $recreate) {
                    $private = $response->json('extendedProperties.private', []);
                    $oldGuestHash = $private['barvelGuest'] ?? '';
                    $attendees = $response->json('attendees', []);
                    $managedGuests = array_values(array_filter($attendees, fn (array $attendee): bool => $this->matchesGuest($attendee, $oldGuestHash)));
                    $keepGuest = $managedGuests !== [] && $currentCustomerEmail !== null && hash('sha256', $currentCustomerEmail) === $oldGuestHash;
                    $guestHash = $keepGuest ? $oldGuestHash : $event['extendedProperties']['private']['barvelGuest'];
                    $patch = $this->withGuestFingerprint($details, $guestHash);

                    if (($private['barvelFingerprint'] ?? null) === $patch['extendedProperties']['private']['barvelFingerprint']
                        && ($guestHash === '' || $keepGuest)) {
                        $this->finishResponse($response, $mapping, $desiredVersion, $connection);

                        return;
                    }
                    if (! $keepGuest && ($managedGuests !== [] || $customerEmail !== null)) {
                        $patch['attendees'] = array_values(array_filter($attendees, fn (array $attendee): bool => ! $this->matchesGuest($attendee, $oldGuestHash)));
                        if ($customerEmail !== null && ! collect($patch['attendees'])->contains(fn (array $attendee): bool => $this->matchesGuest($attendee, $guestHash))) {
                            $patch['attendees'][] = ['email' => $customerEmail, 'responseStatus' => 'needsAction'];
                        }
                    }
                    if (! $this->versionIsCurrent($mapping, $desiredVersion)) {
                        return;
                    }
                    $response = $client->updateEvent($accessToken, $mapping->google_calendar_id, $eventId, $patch,
                        $guestHash !== '' || $managedGuests !== [], $response->json('etag') ?? $response->header('ETag'));
                }
            }
            if ($recreate || in_array($response->status(), [404, 410], true)) {
                $eventId = $this->rotateEventId($mapping, $desiredVersion, $eventId);
                if ($eventId === null || ! $this->versionIsCurrent($mapping, $desiredVersion)) {
                    return;
                }
                $response = $client->insertEvent($accessToken, $mapping->google_calendar_id, $eventId, $event, $customerEmail !== null);
            }

            $this->finishResponse($response, $mapping, $desiredVersion, $connection);
        });
    }

    private function accessToken(BarberGoogleCalendarConnection $connection, GoogleCalendarClient $client): ?string
    {
        if ($connection->token_expires_at?->greaterThan(now()->addMinute()) && is_string($connection->access_token)) {
            return $connection->access_token;
        }

        if (! is_string($connection->refresh_token) || $connection->refresh_token === '') {
            $connection->forceFill(['connected_at' => null, 'sync_status' => 'reconnect_needed', 'sync_error' => 'Vuelve a conectar Google Calendar.'])->save();

            return null;
        }

        $expectedRefreshToken = $connection->refresh_token;
        try {
            $response = $client->refreshToken($expectedRefreshToken);
        } catch (Throwable) {
            throw new RuntimeException('Google Calendar no está disponible temporalmente.');
        }
        if ($response === null) {
            throw new RuntimeException('Google Calendar no está disponible temporalmente.');
        }
        if ($response->status() === 401 || $response->json('error') === 'invalid_grant') {
            $connection->forceFill(['connected_at' => null, 'sync_status' => 'reconnect_needed', 'sync_error' => 'Vuelve a conectar Google Calendar.'])->save();

            return null;
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new RuntimeException('Google Calendar no está disponible temporalmente.');
        }
        $tokens = $response->json();
        if (! $response->successful() || ! is_array($tokens) || ! is_string($tokens['access_token'] ?? null)) {
            $connection->forceFill(['connected_at' => null, 'sync_status' => 'reconnect_needed', 'sync_error' => 'Vuelve a conectar Google Calendar.'])->save();

            return null;
        }

        $connection->refresh();
        if ($connection->connected_at === null || $connection->refresh_token !== $expectedRefreshToken) {
            return null;
        }
        $connection->forceFill([
            'access_token' => $tokens['access_token'],
            'token_expires_at' => now()->addSeconds(max(0, (int) ($tokens['expires_in'] ?? 3600))),
            'sync_status' => 'connected',
            'sync_error' => null,
        ])->save();

        return $tokens['access_token'];
    }

    private function customerEmail(Appointment $appointment): ?string
    {
        $email = trim((string) $appointment->customer?->email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($email) : null;
    }

    /** @param array<string, mixed> $attendee */
    private function matchesGuest(array $attendee, string $guestHash): bool
    {
        return $guestHash !== '' && is_string($attendee['email'] ?? null)
            && hash('sha256', mb_strtolower($attendee['email'])) === $guestHash;
    }

    private function deleteMappedEvent(
        AppointmentGoogleCalendarEvent $mapping,
        int $desiredVersion,
        BarberGoogleCalendarConnection $connection,
        string $accessToken,
        GoogleCalendarClient $client,
    ): void {
        $eventId = $mapping->google_event_id;
        if ($eventId === null) {
            $this->completeMapping($mapping, $desiredVersion, [
                'sync_status' => AppointmentGoogleCalendarEvent::STATUS_SYNCED,
                'last_error' => null,
                'last_synced_at' => now(),
            ]);

            return;
        }

        $remoteResponse = $client->getEvent($accessToken, $mapping->google_calendar_id, $eventId);
        $remote = $remoteResponse->json();
        if ($remoteResponse->status() === 404 || $remoteResponse->status() === 410
            || (is_array($remote) && ($remote['status'] ?? null) === 'cancelled')) {
            $this->completeMapping($mapping, $desiredVersion, [
                'google_event_id' => null,
                'sync_status' => AppointmentGoogleCalendarEvent::STATUS_SYNCED,
                'last_error' => null,
                'last_synced_at' => now(),
            ]);

            return;
        }
        if (! $remoteResponse->successful()) {
            $this->finishResponse($remoteResponse, $mapping, $desiredVersion, $connection);

            return;
        }
        $managedGuestHash = $remote['extendedProperties']['private']['barvelGuest'] ?? '';
        $hasManagedGuest = collect($remote['attendees'] ?? [])->contains(
            fn (array $attendee): bool => $this->matchesGuest($attendee, $managedGuestHash),
        );
        if (! $this->versionIsCurrent($mapping, $desiredVersion)) {
            return;
        }
        $response = $client->deleteEvent($accessToken, $mapping->google_calendar_id, $eventId, $hasManagedGuest,
            $remoteResponse->json('etag') ?? $remoteResponse->header('ETag'));
        if (in_array($response->status(), [404, 410], true) || $response->successful()) {
            $this->completeMapping($mapping, $desiredVersion, [
                'google_event_id' => null,
                'sync_status' => AppointmentGoogleCalendarEvent::STATUS_SYNCED,
                'last_error' => null,
                'last_synced_at' => now(),
            ]);

            return;
        }
        $this->finishResponse($response, $mapping, $desiredVersion, $connection);
    }

    private function ensureEventId(AppointmentGoogleCalendarEvent $mapping, int $desiredVersion): ?string
    {
        $eventId = $mapping->google_event_id;
        if ($eventId === null) {
            $eventId = bin2hex(random_bytes(16));
            $updated = DB::table('appointment_google_calendar_events')
                ->where('id', $mapping->id)
                ->where('desired_version', $desiredVersion)
                ->whereNull('google_event_id')
                ->update(['google_event_id' => $eventId, 'updated_at' => now()]);
            if ($updated !== 1) {
                return null;
            }
        }

        return $eventId;
    }

    private function rotateEventId(AppointmentGoogleCalendarEvent $mapping, int $desiredVersion, string $oldEventId): ?string
    {
        $newEventId = bin2hex(random_bytes(16));
        $updated = DB::table('appointment_google_calendar_events')
            ->where('id', $mapping->id)
            ->where('desired_version', $desiredVersion)
            ->where('google_event_id', $oldEventId)
            ->update(['google_event_id' => $newEventId, 'updated_at' => now()]);

        return $updated === 1 ? $newEventId : null;
    }

    private function versionIsCurrent(AppointmentGoogleCalendarEvent $mapping, int $desiredVersion): bool
    {
        return AppointmentGoogleCalendarEvent::query()
            ->whereKey($mapping->id)
            ->where('desired_version', $desiredVersion)
            ->exists();
    }

    /** @param array<string, mixed> $attributes */
    private function completeMapping(AppointmentGoogleCalendarEvent $mapping, int $desiredVersion, array $attributes): bool
    {
        $attributes['updated_at'] = now();

        return DB::table('appointment_google_calendar_events')
            ->where('id', $mapping->id)
            ->where('desired_version', $desiredVersion)
            ->update($attributes) === 1;
    }

    private function finishResponse(
        Response $response,
        AppointmentGoogleCalendarEvent $mapping,
        int $desiredVersion,
        BarberGoogleCalendarConnection $connection,
    ): void {
        if ($response->status() === 412) {
            throw new RuntimeException('Google Calendar event changed during synchronization.');
        }
        if ($response->status() === 401) {
            $connection->forceFill(['connected_at' => null, 'sync_status' => 'reconnect_needed', 'sync_error' => 'Vuelve a conectar Google Calendar.'])->save();

            return;
        }
        if ($response->status() === 429 || $response->serverError()) {
            throw new RuntimeException('Google Calendar no está disponible temporalmente.');
        }
        if (! $response->successful()) {
            $this->completeMapping($mapping, $desiredVersion, [
                'sync_status' => AppointmentGoogleCalendarEvent::STATUS_ERROR,
                'last_error' => 'No se pudo sincronizar esta cita.',
            ]);

            return;
        }
        if ($this->completeMapping($mapping, $desiredVersion, [
            'sync_status' => AppointmentGoogleCalendarEvent::STATUS_SYNCED,
            'last_error' => null,
            'last_synced_at' => now(),
        ])) {
            $connection->forceFill(['sync_status' => 'connected', 'sync_error' => null])->save();
        }
    }

    /** @return array<string, mixed> */
    private function eventPayload(Appointment $appointment): array
    {
        $timezone = $appointment->barbershop->timezone;
        $startsAt = Carbon::parse($appointment->getRawOriginal('starts_at'), $timezone);
        $endsAt = Carbon::parse($appointment->getRawOriginal('ends_at'), $timezone);

        $customerName = trim((string) $appointment->customer?->name);
        $summary = $appointment->service->name.' · '.$appointment->barber->display_name;
        $description = 'Cita de '.config('app.name');

        if ($customerName !== '') {
            $summary .= ' · '.$customerName;
            $description .= "\nCliente: ".$customerName;
        }

        $location = implode(', ', array_filter(
            array_map(static fn (?string $part): string => trim((string) $part), [
                $appointment->barbershop->street_address,
                $appointment->barbershop->city,
                $appointment->barbershop->region,
            ]),
            static fn (string $part): bool => $part !== '',
        ));

        return [
            'summary' => $summary,
            'description' => $description,
            'location' => $location,
            'start' => ['dateTime' => $startsAt->toRfc3339String(), 'timeZone' => $timezone],
            'end' => ['dateTime' => $endsAt->toRfc3339String(), 'timeZone' => $timezone],
        ];
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function withGuestFingerprint(array $details, string $guestHash): array
    {
        if ($guestHash !== '') {
            $details['guestsCanInviteOthers'] = false;
        }
        $details['extendedProperties'] = ['private' => [
            'barvelFingerprint' => hash('sha256', json_encode([$details, $guestHash], JSON_THROW_ON_ERROR)),
            'barvelGuest' => $guestHash,
        ]];

        return $details;
    }
}
