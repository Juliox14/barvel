<?php

namespace App\Http\Requests;

use App\Models\Barber;
use App\Models\Barbershop;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateBarberServicePricesRequest extends FormRequest
{
    public function authorize(): bool
    {
        $barbershop = $this->route('barbershop');

        return $barbershop instanceof Barbershop
            && Barber::query()
                ->where('barbershop_id', $barbershop->id)
                ->where('user_id', $this->user()?->id)
                ->where('active', true)
                ->exists();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $barbershop = $this->route('barbershop');

        return [
            'service_ids' => ['sometimes', 'array'],
            'service_ids.*' => [
                'required',
                'integer',
                Rule::exists('services', 'id')->where('barbershop_id', $barbershop->id),
            ],
            'service_prices' => ['sometimes', 'array'],
            'service_prices.*' => [
                'nullable',
                'numeric',
                'min:0',
                'max:999999.99',
                'regex:/\A\d{1,6}(?:\.\d{1,2})?\z/',
            ],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $barbershop = $this->route('barbershop');
            $barber = Barber::query()
                ->where('barbershop_id', $barbershop->id)
                ->where('user_id', $this->user()->id)
                ->where('active', true)
                ->firstOrFail();
            $prices = $this->input('service_prices');

            if (! is_array($prices) || $validator->errors()->has('service_prices')) {
                return;
            }

            $serviceIds = array_keys($prices);

            if ($serviceIds === []) {
                return;
            }

            $assignedServiceIds = $barber->services()
                ->whereIn('services.id', $serviceIds)
                ->pluck('services.id')
                ->map(static fn (int $serviceId): string => (string) $serviceId)
                ->all();

            foreach ($serviceIds as $serviceId) {
                if (! in_array((string) $serviceId, $assignedServiceIds, true)) {
                    $validator->errors()->add('service_prices.'.$serviceId, 'Solo puedes editar el precio de tus servicios asignados.');
                }
            }
        }];
    }
}
