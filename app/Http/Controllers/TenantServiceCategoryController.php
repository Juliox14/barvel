<?php

namespace App\Http\Controllers;

use App\Models\Barbershop;
use App\Models\Membership;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class TenantServiceCategoryController extends Controller
{
    public function store(Request $request, Barbershop $barbershop): RedirectResponse
    {
        $this->authorizeManagement($barbershop);

        $validated = $request->validate($this->rules($barbershop));
        $sortOrder = ($barbershop->serviceCategories()->max('sort_order') ?? -1) + 1;

        $barbershop->serviceCategories()->create([
            'name' => $validated['name'],
            'sort_order' => $sortOrder,
        ]);

        return $this->redirectToServices($barbershop, 'Categoría creada correctamente.');
    }

    public function update(Request $request, Barbershop $barbershop, ServiceCategory $serviceCategory): RedirectResponse
    {
        $this->authorizeCategoryManagement($barbershop, $serviceCategory);

        $serviceCategory->update($request->validate($this->rules($barbershop, $serviceCategory)));

        return $this->redirectToServices($barbershop, 'Categoría actualizada correctamente.');
    }

    public function destroy(Barbershop $barbershop, ServiceCategory $serviceCategory): RedirectResponse
    {
        $this->authorizeCategoryManagement($barbershop, $serviceCategory);

        DB::transaction(function () use ($serviceCategory): void {
            $serviceCategory->services()->update(['service_category_id' => null]);
            $serviceCategory->delete();
        });

        return $this->redirectToServices($barbershop, 'Categoría eliminada. Los servicios asociados permanecen sin categoría.');
    }

    public function moveUp(Barbershop $barbershop, ServiceCategory $serviceCategory): RedirectResponse
    {
        $this->move($barbershop, $serviceCategory, 'up');

        return $this->redirectToServices($barbershop);
    }

    public function moveDown(Barbershop $barbershop, ServiceCategory $serviceCategory): RedirectResponse
    {
        $this->move($barbershop, $serviceCategory, 'down');

        return $this->redirectToServices($barbershop);
    }

    private function move(Barbershop $barbershop, ServiceCategory $serviceCategory, string $direction): void
    {
        $this->authorizeCategoryManagement($barbershop, $serviceCategory);

        DB::transaction(function () use ($barbershop, $serviceCategory, $direction): void {
            $categories = $barbershop->serviceCategories()
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();
            $index = $categories->search(fn (ServiceCategory $category): bool => $category->is($serviceCategory));

            if ($index === false) {
                return;
            }

            $neighborIndex = $direction === 'up' ? $index - 1 : $index + 1;

            if (! $categories->has($neighborIndex)) {
                return;
            }

            $neighbor = $categories->get($neighborIndex);
            $sortOrder = $serviceCategory->sort_order;
            $serviceCategory->update(['sort_order' => $neighbor->sort_order]);
            $neighbor->update(['sort_order' => $sortOrder]);
        });
    }

    private function authorizeCategoryManagement(Barbershop $barbershop, ServiceCategory $serviceCategory): void
    {
        abort_unless($serviceCategory->barbershop_id === $barbershop->id, 404);

        $this->authorizeManagement($barbershop);
    }

    private function authorizeManagement(Barbershop $barbershop): void
    {
        /** @var User|null $user */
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
    private function rules(Barbershop $barbershop, ?ServiceCategory $serviceCategory = null): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique(ServiceCategory::class, 'name')
                    ->where(fn ($query) => $query->where('barbershop_id', $barbershop->id))
                    ->ignore($serviceCategory),
            ],
        ];
    }

    private function redirectToServices(Barbershop $barbershop, ?string $status = null): RedirectResponse
    {
        $redirect = redirect()->route('tenant.services.index', $barbershop);

        $formContext = request('form_context');
        if (is_string($formContext) && str_starts_with($formContext, 'category-')) {
            $redirect->with('categories_open', true);
        }

        return $status === null ? $redirect : $redirect->with('status', $status);
    }
}
