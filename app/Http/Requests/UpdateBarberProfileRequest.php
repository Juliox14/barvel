<?php

namespace App\Http\Requests;

use App\Models\Barber;
use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBarberProfileRequest extends FormRequest
{
    public function authorize(): bool
    {
        $barbershop = $this->route('barbershop');
        $user = $this->user();

        return $barbershop instanceof Barbershop
            && $user instanceof User
            && Membership::query()
                ->forTenantRole($barbershop, Membership::ROLE_BARBER)
                ->where('user_id', $user->id)
                ->exists()
            && Barber::query()
                ->where('barbershop_id', $barbershop->id)
                ->where('user_id', $user->id)
                ->where('active', true)
                ->exists();
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'display_name' => ['required', 'string', 'max:255'],
            'active' => ['prohibited'],
            'user_id' => ['prohibited'],
            'barbershop_id' => ['prohibited'],
            'role' => ['prohibited'],
            'roles' => ['prohibited'],
            'additional_roles' => ['prohibited'],
        ];
    }
}
