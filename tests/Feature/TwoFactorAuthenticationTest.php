<?php

namespace Tests\Feature;

use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\User;
use App\Support\TwoFactorAuthentication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_additional_tenant_admin_role_requires_two_factor(): void
    {
        $user = User::factory()->create();
        $shop = Barbershop::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_ACTIVE,
        ]);
        MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_ADMIN,
        ]);

        $this->assertTrue(app(TwoFactorAuthentication::class)->required($user));
    }

    public function test_inactive_additional_tenant_admin_role_does_not_require_two_factor(): void
    {
        $user = User::factory()->create();
        $shop = Barbershop::factory()->create();
        $membership = Membership::factory()->for($user)->for($shop)->create([
            'role' => Membership::ROLE_BARBER,
            'status' => Membership::STATUS_INACTIVE,
        ]);
        MembershipRole::query()->create([
            'membership_id' => $membership->id,
            'role' => Membership::ROLE_ADMIN,
        ]);

        $this->assertFalse(app(TwoFactorAuthentication::class)->required($user));
    }
}
