<?php

namespace App\Livewire\Payments;

use App\Traits\HasPermissionGuard;
use App\Traits\ManagesScheduleModals;
use Livewire\Component;
use Livewire\WithPagination;
use App\Domains\Property\Actions\RegisterLeasePaymentAction;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use Illuminate\Validation\ValidationException;

class LeaseSchedulesIndex extends Component
{
    use WithPagination, HasPermissionGuard, ManagesScheduleModals;

    public string $search   = '';
    public string $status   = '';
    public string $property = '';

    protected function scheduleModel(): string
    {
        return PropertyLeaseSchedule::class;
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

    /**
     * أقساط الملاك لها فعلها الخاص (RegisterLeasePaymentAction) لا فعل
     * المستأجرين: لا صفّ في جدول payments لها، والسداد يُسجَّل بتعديل
     * القسط نفسه. والكومبوننت هنا لا يحسب مالاً — يُحوّل ويُعيد رسم
     * الأخطاء على حقول الواجهة، كما يفعل نظيره بالضبط.
     */
    public function registerPayment(RegisterLeasePaymentAction $action): void
    {
        if (! $this->requirePermission('payments.create')) return;

        $this->validatePaymentForm();

        try {
            $action->execute([
                'property_lease_schedule_id' => $this->payingScheduleId,
                'amount'                     => $this->paymentForm['amount'],
                'payment_method'             => $this->paymentForm['payment_method'],
                'paid_at'                    => $this->paymentForm['paid_at'],
                'reference_number'           => $this->paymentForm['reference_number'],
                'notes'                      => $this->paymentForm['notes'],
                'user_id'                    => auth()->id(),
            ]);
        } catch (ValidationException $e) {
            // مفاتيح الفعل ('amount') ليست مفاتيح الواجهة ('paymentForm.amount')
            foreach ($e->errors() as $field => $messages) {
                $this->addError('paymentForm.'.$field, $messages[0]);
            }

            return;
        }

        $this->showPaymentModal = false;
        $this->dispatch('notify', message: 'تم تسجيل الدفعة بنجاح');
    }

    public function render()
    {
        $schedules = PropertyLeaseSchedule::query()
            ->with(['lease.property'])
            ->when($this->status,   fn ($q) => $q->where('status', $this->status))
            ->when($this->property, fn ($q) => $q->whereHas(
                'lease', fn ($q) => $q->where('property_id', $this->property)
            ))
            ->when($this->search, fn ($q) => $q->whereHas(
                'lease', fn ($q) => $q
                    ->where('owner_name', 'like', "%{$this->search}%")
                    ->orWhereHas('property', fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
            ))
            ->orderBy('due_date')
            ->paginate(20);

        $properties = Property::where('ownership_type', 'leased')->orderBy('name')->get(['id', 'name']);

        $baseQuery = PropertyLeaseSchedule::query()
            ->when($this->status,   fn ($q) => $q->where('status', $this->status))
            ->when($this->property, fn ($q) => $q->whereHas(
                'lease', fn ($q) => $q->where('property_id', $this->property)
            ))
            ->when($this->search, fn ($q) => $q->whereHas(
                'lease', fn ($q) => $q
                    ->where('owner_name', 'like', "%{$this->search}%")
                    ->orWhereHas('property', fn ($q) => $q->where('name', 'like', "%{$this->search}%"))
            ));

        $totals = [
            'total'     => (clone $baseQuery)->sum('amount'),
            'paid'      => (clone $baseQuery)->sum('paid_amount'),
            'remaining' => (clone $baseQuery)->sum('remaining_amount'),
            'overdue'   => (clone $baseQuery)->where('status', 'overdue')->sum('remaining_amount'),
        ];

        return view('livewire.payments.lease-schedules-index', compact('schedules', 'properties', 'totals'))
            ->layout('layouts.app', ['title' => 'دفعات الملاك']);
    }
}
