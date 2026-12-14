<?php

declare(strict_types=1);

namespace App\Domains\Admin\Http\Controllers;

use App\Domains\Admin\Services\CustomerModuleAccessService;
use App\Http\Controllers\Controller;
use App\Models\Tenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CustomerModuleSettingsController extends Controller
{
    public function __construct(
        private readonly CustomerModuleAccessService $modules,
    ) {}

    public function index(Request $request): View
    {
        $state = $this->modules->state();
        $hiddenIds = [];
        foreach ($state as $row) {
            foreach ($row['hidden_tenant_ids'] as $id) {
                $hiddenIds[] = $id;
            }
        }

        $customers = $this->modules->selectableCustomers(array_values(array_unique($hiddenIds)));
        $previewId = trim((string) $request->query('customer', ''));
        $preview = null;

        if ($previewId !== '') {
            $tenant = Tenant::query()->find($previewId);
            if ($tenant !== null) {
                $rows = [];
                foreach ($this->modules->catalog() as $key => $module) {
                    $rows[] = [
                        'key' => $key,
                        'label' => $module['label'],
                        'visible' => $this->modules->visibleForTenant($key, (string) $tenant->id),
                        'enabled' => $state[$key]['enabled'],
                        'excluded' => in_array((string) $tenant->id, $state[$key]['hidden_tenant_ids'], true),
                    ];
                }
                $preview = [
                    'id' => (string) $tenant->id,
                    'name' => (string) ($tenant->company_name ?: $tenant->name),
                    'rows' => $rows,
                ];
            }
        }

        return view('admin.customer-modules.index', [
            'catalog' => $this->modules->catalog(),
            'groups' => $this->modules->groups(),
            'state' => $state,
            'summary' => $this->modules->summary(),
            'customers' => $customers,
            'preview' => $preview,
            'previewId' => $previewId,
        ]);
    }

    public function update(Request $request, string $module): RedirectResponse
    {
        abort_unless($this->modules->hasModule($module), 404);

        $validated = $request->validate([
            'enabled' => ['required', 'in:0,1'],
            'note' => ['nullable', 'string', 'max:500'],
            'hidden_tenant_ids' => ['nullable', 'array'],
            'hidden_tenant_ids.*' => ['string', Rule::exists(Tenant::class, 'id')],
        ]);

        $this->modules->saveModule(
            $module,
            (string) $validated['enabled'] === '1',
            array_values($validated['hidden_tenant_ids'] ?? []),
            (string) ($validated['note'] ?? ''),
            auth('admin')->user()?->name,
        );

        $label = (string) ($this->modules->catalog()[$module]['label'] ?? $module);

        return redirect()
            ->route('admin.customer-modules.index', ['open' => $module])
            ->with('status', $label.' visibility saved.');
    }

    public function reset(string $module): RedirectResponse
    {
        abort_unless($this->modules->hasModule($module), 404);

        $this->modules->resetModule($module);
        $label = (string) ($this->modules->catalog()[$module]['label'] ?? $module);

        return redirect()
            ->route('admin.customer-modules.index', ['open' => $module])
            ->with('status', $label.' restored to the default: visible to every customer.');
    }
}
