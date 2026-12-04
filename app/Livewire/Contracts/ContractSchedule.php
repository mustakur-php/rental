<?php

namespace App\Livewire\Contracts;

use App\Traits\HasPermissionGuard;
use App\Traits\ManagesScheduleModals;
use Livewire\Component;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Actions\ReversePaymentAction;
use Illuminate\Validation\ValidationException;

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

    // ─── تصحيح دفعة بقيد معاكس (FIN-08) ──────────────

    public bool   $showReverseModal  = false;
    public ?int   $reversingPaymentId = null;
    public string $reversalReason    = '';

    public function openReverseModal(int $paymentId): void
    {
        $this->resetValidation();
        $this->reversingPaymentId = $paymentId;
        $this->reversalReason     = '';
        $this->showReverseModal   = true;
    }

    public function reversePayment(ReversePaymentAction $action): void
    {
        // قرار المستخدم: المحاسب والمدير العام، بـ payments.edit
        // الموجودة لا بصلاحية جديدة.
        if (! $this->requirePermission('payments.edit')) return;

        try {
            $action->execute($this->reversingPaymentId, $this->reversalReason);
        } catch (ValidationException $e) {
            // مفاتيح الفعل ('reason') ليست مفاتيح الواجهة
            foreach ($e->errors() as $messages) {
                $this->addError('reversalReason', $messages[0]);
            }

            return;
        }

        $this->showReverseModal   = false;
        $this->reversingPaymentId = null;
        $this->dispatch('notify', message: 'تم تصحيح الدفعة بقيد معاكس');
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
