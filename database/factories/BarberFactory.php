<?php

namespace Database\Factories;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Barber>
 */
class BarberFactory extends Factory
{
    public function configure(): static
    {
        return $this->afterCreating(function (Barber $barber): void {
            Membership::query()->firstOrCreate(
                ['user_id' => $barber->user_id, 'barbershop_id' => $barber->barbershop_id],
                ['role' => Membership::ROLE_BARBER, 'status' => Membership::STATUS_ACTIVE],
            );
        });
    }

    public function definition(): array
    {
        return [
            'barbershop_id' => Barbershop::factory(),
            'user_id' => User::factory(),
            'display_name' => fake()->name(),
            'active' => true,
        ];
    }
}
