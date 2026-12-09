<?php

namespace App\Models;

use Database\Factories\MembershipFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

#[Fillable(['user_id', 'barbershop_id', 'role', 'status'])]
class Membership extends Model
{
    /** @use HasFactory<MembershipFactory> */
    use HasFactory;

    public const ROLE_OWNER = 'owner';

    public const ROLE_ADMIN = 'admin';

    public const ROLE_BARBER = 'barber';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_INACTIVE = 'inactive';

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function barbershop(): BelongsTo
    {
        return $this->belongsTo(Barbershop::class);
    }

    public function additionalRoles(): HasMany
    {
        return $this->hasMany(MembershipRole::class);
    }

    /**
     * @return array<int, string>
     */
    public function effectiveRoles(): array
    {
        $roles = [$this->role];

        if ($this->role === self::ROLE_OWNER) {
            $roles[] = self::ROLE_ADMIN;
        }

        foreach ($this->additionalRoles()->pluck('role') as $role) {
            if (! in_array($role, $roles, true)) {
                $roles[] = $role;
            }
        }

        return $roles;
    }

    public function hasRole(string $role): bool
    {
        if ($role === self::ROLE_ADMIN && $this->role === self::ROLE_OWNER) {
            return true;
        }

        return $this->role === $role || $this->additionalRoles()->where('role', $role)->exists();
    }

    public function canManageTenant(): bool
    {
        return $this->hasRole(self::ROLE_ADMIN);
    }

    public function canWorkAsBarber(): bool
    {
        return $this->hasRole(self::ROLE_BARBER);
    }

    /**
     * @param  array<int, string>  $roles
     * @return array<int, string>
     */
    public static function normalizeAdditionalRoles(array $roles, string $primaryRole): array
    {
        if (! in_array($primaryRole, [self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_BARBER], true)) {
            throw new InvalidArgumentException('The primary membership role is invalid.');
        }

        $normalizedRoles = [];

        foreach ($roles as $role) {
            if (! is_string($role) || ! in_array($role, [self::ROLE_OWNER, self::ROLE_ADMIN, self::ROLE_BARBER], true)) {
                throw new InvalidArgumentException('An additional membership role is invalid.');
            }

            if ($role === self::ROLE_OWNER && $primaryRole !== self::ROLE_OWNER) {
                throw new InvalidArgumentException('The owner role must remain the primary membership role.');
            }

            if ($role === self::ROLE_OWNER || $role === $primaryRole) {
                continue;
            }

            if ($primaryRole === self::ROLE_OWNER && $role === self::ROLE_ADMIN) {
                continue;
            }

            if (! in_array($role, $normalizedRoles, true)) {
                $normalizedRoles[] = $role;
            }
        }

        return $normalizedRoles;
    }

    /**
     * Scope memberships to active members with an effective role in one tenant.
     */
    #[Scope]
    protected function forTenantRole(Builder $query, Barbershop|int $barbershop, string $role): void
    {
        $barbershopId = $barbershop instanceof Barbershop ? $barbershop->getKey() : $barbershop;

        $query->where('barbershop_id', $barbershopId)
            ->where('status', self::STATUS_ACTIVE)
            ->where(function (Builder $query) use ($role): void {
                $query->where('role', $role)
                    ->orWhereHas('additionalRoles', fn (Builder $roles): Builder => $roles->where('role', $role));

                if ($role === self::ROLE_ADMIN) {
                    $query->orWhere('role', self::ROLE_OWNER);
                }
            });
    }
}
