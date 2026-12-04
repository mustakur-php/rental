<?php

namespace App\Livewire\Archive;

use App\Domains\Contract\Models\Contract;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Tenant\Services\DataRetentionService;
use App\Domains\Unit\Models\Unit;
use App\Traits\HasPermissionGuard;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ArchiveIndex extends Component
{
    use HasPermissionGuard;

    public string $tab = 'properties';

    public function setTab(string $tab): void
    {
        if (! in_array($tab, ['properties', 'units', 'tenants', 'contracts', 'retention'], true)) {
            return;
        }

        $this->tab = $tab;
    }

    // ─── محو المعرّفات الشخصية (CMP-01) ───────────────

    public ?int $anonymizingTenantId = null;

    public function confirmAnonymize(int $tenantId): void
    {
        $this->anonymizingTenantId = $tenantId;
    }

    public function anonymizeTenant(DataRetentionService $retention): void
    {
        // صلاحية مستقلّة عن tenants.archive: الأرشفة إخفاءٌ يُراجَع
        // والمحو لا يُسترجع، فلا يصحّ أن يفتحهما مفتاح واحد.
        if (! $this->requirePermission('tenants.anonymize')) return;

        $tenant = Tenant::findOrFail($this->anonymizingTenantId);

        try {
            $retention->anonymize($tenant);
        } catch (ValidationException $e) {
            $this->anonymizingTenantId = null;
            $this->dispatch('notify', message: $e->errors()['tenant'][0] ?? 'تعذّر المحو');

            return;
        }

        $this->anonymizingTenantId = null;
        $this->dispatch('notify', message: 'مُحيت المعرّفات الشخصية. السجل المالي والعقود كما هي.');
    }

    public function restore(string $type, int $id): void
    {
        // Each type requires its own permission
        $permissionMap = [
            'property' => 'properties.archive',
            'unit'     => 'units.archive',
            'tenant'   => 'tenants.archive',
            'contract' => 'contracts.terminate',
        ];

        $permission = $permissionMap[$type] ?? null;
        if (! $permission || ! $this->requirePermission($permission)) return;

        match ($type) {
            'property' => $this->restoreProperty($id),
            'unit'     => Unit::archived()->findOrFail($id)->update($this->restoreData()),
            'tenant'   => Tenant::archived()->findOrFail($id)->update($this->restoreData()),
            'contract' => Contract::archived()->findOrFail($id)->update($this->restoreData()),
            default    => null,
        };

        $this->dispatch('notify', message: 'تمت إعادة التفعيل بنجاح');
    }

    protected function restoreProperty(int $id): void
    {
        $property = Property::archived()->findOrFail($id);
        $property->update($this->restoreData());

        $property->units()->whereNotNull('archived_at')->update($this->restoreData());
        $property->leases()->whereNotNull('archived_at')->update($this->restoreData());
    }

    protected function restoreData(): array
    {
        return [
            'archived_at' => null,
            'archived_reason' => null,
            'archived_notes' => null,
        ];
    }

    public function render()
    {
        $retention = app(DataRetentionService::class);

        return view('livewire.archive.archive-index', [
            'properties' => Property::archived()->latest('archived_at')->get(),
            'units' => Unit::archived()->with('property')->latest('archived_at')->get(),
            'tenants' => Tenant::archived()->withCount('contracts')->latest('archived_at')->get(),
            'contracts' => Contract::archived()->with(['tenant', 'unit.property'])->latest('archived_at')->get(),
            // استعلامٌ بثلاث whereDoesntHave؛ لا يُشغَّل إلا على تبويبه
            'dueForErasure' => $this->tab === 'retention'
                ? $retention->eligible()->withCount('contracts')->orderBy('code')->get()
                : collect(),
            'retentionYears' => $retention->retentionYears(),
        ])->layout('layouts.app', ['title' => 'الأرشيف']);
    }
}
