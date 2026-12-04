<?php

namespace App\Livewire\Contracts;

use App\Domains\Contract\Actions\TerminateContractAction;
use App\Domains\Contract\Data\TerminateContractData;
use App\Domains\Contract\Models\Contract;
use App\Enums\PaymentScheduleStatus;
use App\Traits\HasPermissionGuard;
use Livewire\Component;
use Livewire\WithPagination;

class ContractIndex extends Component
{
    use WithPagination, HasPermissionGuard;

    public string $search = '';
    public string $status = '';

    // ─── إنهاء العقد ─────────────────────────────────
    public bool  $showTerminateModal      = false;
    public ?int  $terminatingContractId   = null;

    public array $terminateForm = [
        'date'   => '',
        'reason' => '',
        'notes'  => '',
    ];

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    // معلومات الأقساط المتأخرة (تُحمَّل عند فتح الموديل)
    public array $overdueDebt = ['count' => 0, 'amount' => 0.0];

    // ─── فتح موديل الإنهاء ───────────────────────────
    public function openTerminateModal(int $contractId): void
    {
        $this->resetValidation();
        $this->terminatingContractId = $contractId;
        $this->terminateForm = [
            'date'   => now()->toDateString(),
            'reason' => '',
            'notes'  => '',
        ];

        // حساب الديون المتأخرة الموجودة قبل الإنهاء
        $overdue = \App\Domains\Payment\Models\PaymentSchedule::where('contract_id', $contractId)
            ->where('status', PaymentScheduleStatus::Overdue->value)
            ->where('remaining_amount', '>', 0)
            ->get();

        $this->overdueDebt = [
            'count'  => $overdue->count(),
            'amount' => (float) $overdue->sum('remaining_amount'),
        ];

        $this->showTerminateModal = true;
    }

    // ─── تنفيذ الإنهاء ───────────────────────────────
    public function terminateContract(TerminateContractAction $action): void
    {
        if (! $this->requirePermission('contracts.terminate')) return;

        // التحقق هنا لأنه تحقّق نموذجٍ برسائل حقول الواجهة، أمّا شروط
        // العملية نفسها (نشط، غير مؤرشف) فداخل الفعل.
        $this->validate([
            'terminateForm.date'   => ['required', 'date'],
            'terminateForm.reason' => ['required', 'string'],
        ], [
            'terminateForm.date.required'   => 'تاريخ الإنهاء إلزامي',
            'terminateForm.reason.required' => 'سبب الإنهاء إلزامي',
        ]);

        $action->execute(
            $this->terminatingContractId,
            TerminateContractData::fromForm($this->terminateForm)
        );

        $this->showTerminateModal = false;
        $this->terminatingContractId = null;
        $this->dispatch('notify', message: 'تم إنهاء العقد وتحرير الوحدة بنجاح');
    }

    // ─── أرشفة العقود غير النشطة ─────────────────────
    public function archiveContract(int $contractId): void
    {
        if (! $this->requirePermission('contracts.archive')) return;
        Contract::findOrFail($contractId)->update([
            'archived_at'     => now(),
            'archived_reason' => 'archived_from_contracts',
        ]);

        $this->dispatch('notify', message: 'تم نقل العقد إلى الأرشيف');
    }

    public function render()
    {
        $contracts = Contract::query()
            ->notArchived()
            ->with(['tenant', 'unit.property'])
            ->withCount('paymentSchedules')
            ->when($this->search, function ($q) {
                $q->where(function ($q) {
                    $q->where('code', 'like', '%' . $this->search . '%')
                      ->orWhereHas('tenant', fn ($q) => $q->where('name', 'like', '%' . $this->search . '%'))
                      ->orWhereHas('unit', fn ($q) => $q->where('name', 'like', '%' . $this->search . '%'));
                });
            })
            ->when($this->status, fn ($q) => $q->where('status', $this->status))
            ->latest()
            ->paginate(15);

        return view('livewire.contracts.contract-index', compact('contracts'))
            ->layout('layouts.app', ['title' => 'العقود']);
    }
}
