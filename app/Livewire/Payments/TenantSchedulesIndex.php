<?php

namespace App\Livewire\Payments;

use App\Traits\HasPermissionGuard;
use App\Traits\ManagesScheduleModals;
use Livewire\Component;
use Livewire\WithPagination;
use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;

class TenantSchedulesIndex extends Component
{
    use WithPagination, HasPermissionGuard, ManagesScheduleModals;

    public string $search   = '';
    public string $status   = '';
    public string $property = '';

    protected function scheduleModel(): string
    {
        return PaymentSchedule::class;
    }

    public function mount(): void
    {
        $this->initPaymentForm();

        // لا تُحدَّث حالات التأخير هنا: عرض صفحة يجب ألا يُعدّل بيانات مالية.
        // notifications:sync يتكفّل بذلك كل ساعة، و<x-sync-stale-warning> يحذّر إن توقف.
    }

    public function updatingSearch(): void   { $this->resetPage(); }
    public function updatingStatus(): void   { $this->resetPage(); }
    public function updatingProperty(): void { $this->resetPage(); }

    public function registerPayment(RegisterPaymentAction $action): void
    {
        if (! $this->requirePermission('payments.create')) return;

        $this->validatePaymentForm();
        $this->registerPaymentThroughAction($action);
    }

    public function render()
    {
        // الاستعلام الأساسي: استثناء العقود المؤرشفة والأقساط الملغاة (ما لم يُختَر فلتر "ملغي" صراحةً)
        $base = PaymentSchedule::query()
            ->whereHas('contract', fn ($q) => $q->whereNull('archived_at'))
            ->when(
                $this->status !== 'cancelled',
                fn ($q) => $q->where('status', '!=', 'cancelled')
            )
            ->when($this->status, fn ($q) => $q->where('status', $this->status))
            ->when($this->property, fn ($q) => $q->whereHas(
                'contract.unit', fn ($q) => $q->where('property_id', $this->property)
            ))
            ->when($this->search, fn ($q) => $q->whereHas(
                'contract', fn ($q) => $q
                    ->whereHas('tenant', fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
                    ->orWhere('code', 'like', "%{$this->search}%")
            ));

        $schedules = (clone $base)
            ->with(['contract.tenant', 'contract.unit.property'])
            ->orderBy('due_date')
            ->paginate(20);

        $properties = Property::notArchived()->orderBy('name')->get(['id', 'name']);

        // KPIs: تستثني الأقساط الملغاة دائماً بغض النظر عن الفلتر
        $kpiBase = PaymentSchedule::query()
            ->whereHas('contract', fn ($q) => $q->whereNull('archived_at'))
            ->where('status', '!=', 'cancelled')
            ->when($this->property, fn ($q) => $q->whereHas(
                'contract.unit', fn ($q) => $q->where('property_id', $this->property)
            ))
            ->when($this->search, fn ($q) => $q->whereHas(
                'contract', fn ($q) => $q
                    ->whereHas('tenant', fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
                    ->orWhere('code', 'like', "%{$this->search}%")
            ));

        $totals = [
            'total'     => (clone $kpiBase)->sum('total_amount'),
            'paid'      => (clone $kpiBase)->sum('paid_amount'),
            'remaining' => (clone $kpiBase)->sum('remaining_amount'),
            'overdue'   => (clone $kpiBase)->where('status', 'overdue')->sum('remaining_amount'),
        ];

        return view('livewire.payments.tenant-schedules-index', compact('schedules', 'properties', 'totals'))
            ->layout('layouts.app', ['title' => 'دفعات المستأجرين']);
    }
}
