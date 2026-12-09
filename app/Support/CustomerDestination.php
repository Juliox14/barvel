<?php

namespace App\Support;

use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;

final class CustomerDestination
{
    /** @return array{route: string, parameters: array<string, mixed>, label: string} */
    public static function forBarbershop(User $user, Barbershop $barbershop): array
    {
        $customer = $user->customers()->where('barbershop_id', $barbershop->getKey())->exists();
        if ($customer) {
            if ($user->email_verified_at === null) {
                return [
                    'route' => 'customer.auth.verification.notice',
                    'parameters' => ['barbershop' => $barbershop],
                    'label' => 'Verificar correo',
                ];
            }

            return [
                'route' => 'customer.profile.show',
                'parameters' => ['barbershop' => $barbershop],
                'label' => 'Mi perfil',
            ];
        }

        if ($barbershop->status !== Barbershop::STATUS_ACTIVE) {
            $customers = $user->customers()->with('barbershop')->get();
            if ($customers->count() === 1 && $customers->first()->barbershop !== null) {
                return self::forBarbershop($user, $customers->first()->barbershop);
            }

            if ($customers->count() > 1) {
                return [
                    'route' => 'customer.access.selector',
                    'parameters' => [],
                    'label' => 'Mis barberías',
                ];
            }

            return [
                'route' => 'customer.access.show',
                'parameters' => [],
                'label' => 'Acceso de clientes',
            ];
        }

        return [
            'route' => 'public.booking.create',
            'parameters' => ['barbershop' => $barbershop],
            'label' => 'Reservar cita',
        ];
    }

    /** @return array{route: string, parameters: array<string, mixed>, label: string}|null */
    public static function forUser(User $user): ?array
    {
        if ($user->is_platform_admin) {
            return TenantDashboard::destinationFor($user);
        }

        $memberships = TenantDashboard::activeMembershipsFor($user);
        if ($memberships->isNotEmpty()) {
            return TenantDashboard::destinationFor($user);
        }

        $customers = $user->customers()->with('barbershop')->get();
        if ($customers->count() === 1) {
            $barbershop = $customers->first()->barbershop;

            return $barbershop === null ? null : self::forBarbershop($user, $barbershop);
        }

        if ($customers->count() > 1) {
            return [
                'route' => 'customer.access.selector',
                'parameters' => [],
                'label' => 'Mis barberías',
            ];
        }

        return [
            'route' => 'customer.access.show',
            'parameters' => [],
            'label' => 'Acceso de clientes',
        ];
    }

    public static function isStaffMembership(?Membership $membership): bool
    {
        return $membership !== null;
    }
}
