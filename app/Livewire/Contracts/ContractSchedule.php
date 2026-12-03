<?php

namespace App\Livewire\Contracts;

use App\Traits\HasPermissionGuard;
use App\Traits\ManagesScheduleModals;
use Livewire\Component;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Payment\Actions\RegisterPaymentAction;

class ContractSchedule extends Component
{
    use HasPermissionGuard, ManagesScheduleModals;

    public Contract $contract;

    protected function scheduleModel(): string
    {
        return PaymentSchedule::class;
    }

    public function mount(Contract $contract): void
    {
        $this->contract = $contract;
        $this->initPaymentForm();
    }

    public function registerPayment(RegisterPaymentAction $action): void
    {
        if (! $this->requirePermission('payments.create')) return;

        $this->validatePaymentForm();
        $this->registerPaymentThroughAction($action);
    }

    public function render()
    {
        $schedules = PaymentSchedule::query()
            ->where('contract_id', $this->contract->id)
            ->with('payments')
            ->orderBy('installment_no')
            ->get();

        $summary = [
            'total'     => $schedules->sum('total_amount'),
            'paid'      => $schedules->sum('paid_amount'),
            'remaining' => $schedules->sum('remaining_amount'),
        ];

        return view('livewire.contracts.contract-schedule', compact('schedules', 'summary'))
            ->layout('layouts.app', ['title' => 'جدول الدفع - ' . $this->contract->code]);
    }
}
