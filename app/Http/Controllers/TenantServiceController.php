<?php

namespace App\Http\Controllers;

use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Support\TableSort;
use App\Support\TenantDashboard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class TenantServiceController extends Controller
{
    public function index(Request $request, Barbershop $barbershop): View
    {
        $this->authorizeManagement($barbershop);

        /** @var User $user */
        $user = $request->user();

        $sortColumns = [
            'name' => 'services.name',
            'description' => 'services.description',
            'price' => 'services.price',
            'duration' => 'services.duration_minutes',
            'status' => static function ($query, string $direction): void {
                $query->orderByRaw("CASE WHEN services.active = 1 THEN 'Activo' ELSE 'Inactivo' END {$direction}");
            },
        ];
        $sortState = TableSort::state($request, $sortColumns, 'status', 'desc');
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'category' => ['nullable', 'string', 'regex:/^(uncategorized|[1-9][0-9]*)$/'],
            'status' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);
        $search = trim($filters['search'] ?? '');
        $category = $filters['category'] ?? '';
        $status = $filters['status'] ?? '';
        $servicesQuery = $barbershop->services()->getQuery();
        if ($search !== '') {
            $servicesQuery->where(function ($query) use ($search): void {
                $query->whereLike('services.name', '%'.$search.'%')
                    ->orWhereLike('services.description', '%'.$search.'%');
            });
        }
        if ($category === 'uncategorized') {
            $servicesQuery->whereNull('service_category_id');
        } elseif ($category !== '') {
            $servicesQuery->where('service_category_id', $category);
        }
        if ($status !== '') {
            $servicesQuery->where('active', $status === 'active');
        }
        if ($sortState['requested']) {
            TableSort::apply($servicesQuery, $sortColumns, $sortState['sort'], $sortState['direction']);
        } else {
            $servicesQuery->orderBy('active', 'desc')->orderBy('name')->orderBy('services.id');
        }
        $services = $servicesQuery->with('category')->get();
        $serviceCategories = $barbershop->serviceCategories()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return view('tenant.services-index', [
            'barbershop' => $barbershop,
            'services' => $services,
            'serviceCategories' => $serviceCategories,
            'sortState' => $sortState,
            'filters' => ['search' => $search, 'category' => $category, 'status' => $status],
            'hasFilters' => $search !== '' || $category !== '' || $status !== '',
            'roleLabel' => TenantDashboard::roleLabel(TenantDashboard::membershipFor($user, $barbershop)),
            'canManageMembers' => true,
        ]);
    }

    public function store(Request $request, Barbershop $barbershop): RedirectResponse
    {
        $this->authorizeManagement($barbershop);

        $validated = $request->validate($this->rules($barbershop));

        $barbershop->services()->create([
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price' => $validated['price'],
            'duration_minutes' => $validated['duration_minutes'],
            'active' => $validated['active'] ?? true,
            'service_category_id' => $validated['service_category_id'] ?? null,
        ]);

        return redirect()
            ->route('tenant.services.index', $barbershop)
            ->with('status', 'Servicio creado correctamente.');
    }

    public function update(Request $request, Barbershop $barbershop, Service $service): RedirectResponse
    {
        abort_unless($service->barbershop_id === $barbershop->id, 404);

        $this->authorizeManagement($barbershop);

        $validated = $request->validate($this->rules($barbershop, $service));

        $serviceAttributes = [
            'name' => $validated['name'],
            'description' => $validated['description'] ?? null,
            'price' => $validated['price'],
            'duration_minutes' => $validated['duration_minutes'],
            'active' => (bool) $validated['active'],
        ];

        if (array_key_exists('service_category_id', $validated)) {
            $serviceAttributes['service_category_id'] = $validated['service_category_id'];
        }

        $service->update($serviceAttributes);

        return redirect()
            ->route('tenant.services.index', $barbershop)
            ->with('status', 'Servicio actualizado correctamente.');
    }

    private function authorizeManagement(Barbershop $barbershop): void
    {
        $user = request()->user();

        abort_unless($user !== null, 403);

        if ($user->is_platform_admin) {
            return;
        }

        $canManage = Membership::query()
            ->forTenantRole($barbershop, Membership::ROLE_ADMIN)
            ->where('user_id', $user->id)
            ->exists();

        abort_unless($canManage, 403);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(Barbershop $barbershop, ?Service $service = null): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique(Service::class, 'name')
                    ->where(fn ($query) => $query->where('barbershop_id', $barbershop->id))
                    ->ignore($service),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'price' => ['required', 'numeric', 'min:0'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'active' => [$service === null ? 'sometimes' : 'required', 'boolean'],
            'service_category_id' => [
                'nullable',
                'integer',
                Rule::exists(ServiceCategory::class, 'id')
                    ->where(fn ($query) => $query->where('barbershop_id', $barbershop->id)),
            ],
        ];
    }
}
