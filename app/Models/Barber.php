<?php

namespace App\Models;

use Database\Factories\BarberFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['barbershop_id', 'user_id', 'display_name', 'active'])]
class Barber extends Model
{
    /** @use HasFactory<BarberFactory> */
    use HasFactory;

    protected static function booted(): void
    {
        static::created(function (Barber $barber): void {
            $serviceIds = Service::query()
                ->where('barbershop_id', $barber->barbershop_id)
                ->pluck('id');

            $barber->services()->sync($serviceIds);
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function barbershop(): BelongsTo
    {
        return $this->belongsTo(Barbershop::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class)->withPivot('price_override');
    }

    public function availabilities(): HasMany
    {
        return $this->hasMany(BarberAvailability::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function googleCalendarConnection(): HasOne
    {
        return $this->hasOne(BarberGoogleCalendarConnection::class);
    }

    #[Scope]
    protected function bookable(Builder $query, Barbershop|int $barbershop): void
    {
        $barbershopId = $barbershop instanceof Barbershop ? $barbershop->getKey() : $barbershop;

        $query->where('barbers.barbershop_id', $barbershopId)
            ->where('active', true)
            ->whereExists(Membership::query()
                ->forTenantRole($barbershop, Membership::ROLE_BARBER)
                ->selectRaw('1')
                ->whereColumn('memberships.user_id', 'barbers.user_id'));
    }

    public function isBookable(): bool
    {
        return static::query()->whereKey($this->getKey())->bookable($this->barbershop_id)->exists();
    }
}
