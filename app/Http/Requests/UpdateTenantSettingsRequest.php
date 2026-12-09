<?php

namespace App\Http\Requests;

use App\Models\Barbershop;
use App\Models\Membership;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTenantSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $barbershop = $this->route('barbershop');
        $user = $this->user();

        return $barbershop instanceof Barbershop
            && $user !== null
            && ($user->is_platform_admin || Membership::query()
                ->forTenantRole($barbershop, Membership::ROLE_ADMIN)
                ->where('user_id', $user->id)
                ->exists());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'barbers_can_edit_service_prices' => ['sometimes', 'boolean'],
            'booking_assignment_policy' => ['sometimes', 'required', 'in:lowest_price,least_daily_appointments,stable_order'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'booking_assignment_policy.in' => 'Selecciona una política de asignación válida.',
            'booking_assignment_policy.required' => 'Selecciona una política de asignación válida.',
        ];
    }
}
