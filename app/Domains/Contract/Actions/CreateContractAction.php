<?php

namespace App\Domains\Contract\Actions;

use App\Domains\Contract\Data\ContractData;
use App\Domains\Contract\Models\Contract;
use App\Domains\Contract\Models\ContractPeriod;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Payment\Services\BillingCycle;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Enums\ContractStatus;
use App\Enums\PaymentScheduleStatus;
use App\Enums\UnitStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateContractAction
{
    public function execute(ContractData $data): Contract
    {
        return DB::transaction(function () use ($data) {
            Tenant::query()
                ->notArchived()
                ->where('status', 'active')
                ->findOrFail($data->tenantId);

            $unit = Unit::query()
                ->notArchived()
                ->whereHas('property', fn ($q) => $q->notArchived())
                ->where('status', UnitStatus::Vacant->value)
                ->with('property')
                ->findOrFail($data->unitId);

            $hasActiveContract = Contract::query()
                ->notArchived()
                ->where('unit_id', $unit->id)
                ->where('status', ContractStatus::Active->value)
                ->exists();

            if ($hasActiveContract) {
                throw ValidationException::withMessages([
                    'unit_id' => 'لا يمكن إنشاء عقد جديد على وحدة لديها عقد نشط.',
                ]);
            }

            $installmentsCount = $this->installmentsCount($data->startDate, $data->endDate, $data->billingCycle);
            $vatAmount = round($data->totalAmount * ($data->vatRate / 100), 2);
            $totalWithVat = round($data->totalAmount + $vatAmount, 2);

            $contract = Contract::query()->create([
                'tenant_id' => $data->tenantId,
                'unit_id' => $data->unitId,
                'code' => $this->generateCode(),
                // داخل المعاملة لا بعدها: رقم إيجار كان يُكتب بـ update()
                // من الكومبوننت بعد إغلاقها، وانقطاعٌ في تلك الفجوة يترك
                // عقداً نشطاً ووحدةً مؤجَّرة بلا رقم — ولا شاشة في النظام
                // تعدّل هذا الحقل بعد الإنشاء.
                'ejar_number' => $data->ejarNumber,
                'contract_file_path' => $data->contractFilePath,
                'start_date' => $data->startDate,
                'end_date' => $data->endDate,
                'total_contract_amount' => $data->totalAmount,
                'vat_rate' => $data->vatRate,
                'vat_amount' => $vatAmount,
                'total_with_vat' => $totalWithVat,
                'deposit_amount' => $data->depositAmount,
                'currency' => 'SAR',
                'payment_cycle' => $data->billingCycle,
                'installments_count' => $installmentsCount,
                'status' => ContractStatus::Active->value,
                'notes' => $data->notes,
            ]);

            if (! empty($data->manualSchedules)) {
                $this->createManualPaymentSchedules($contract, $data->manualSchedules);
            } elseif (! empty($data->periods)) {
                $this->saveContractPeriods($contract, $data->periods);
                $this->createPaymentSchedulesFromPeriods($contract, $data->periods);
            } else {
                $this->createPaymentSchedules($contract, $installmentsCount);
            }

            $unit->update(['status' => UnitStatus::Rented->value]);

            return $contract->load(['tenant', 'unit', 'paymentSchedules']);
        });
    }

    private function installmentsCount(string $startDate, string $endDate, string $cycle): int
    {
        // كان هذا الحساب منسوخاً هنا وفي حساب عقود الملاك، متطابقاً
        // حرفياً — وهذا ما يجعل التباعد خطيراً. المصدر الآن واحد،
        // وشرح الحدّ الشامل والتقريب للأعلى في BillingCycle.
        return BillingCycle::installmentsBetween($startDate, $endDate, $cycle);
    }

    private function createPaymentSchedules(Contract $contract, int $installmentsCount): void
    {
        $baseInstallment = round($contract->total_contract_amount / $installmentsCount, 2);
        $vatInstallment = round($contract->vat_amount / $installmentsCount, 2);

        $startDate = Carbon::parse($contract->start_date);
        $monthStep = $this->cycleMonths($contract->payment_cycle);

        for ($i = 1; $i <= $installmentsCount; $i++) {
            $baseAmount = $i === $installmentsCount
                ? round((float) $contract->total_contract_amount - ($baseInstallment * ($installmentsCount - 1)), 2)
                : $baseInstallment;
            $vatAmount = $i === $installmentsCount
                ? round((float) $contract->vat_amount - ($vatInstallment * ($installmentsCount - 1)), 2)
                : $vatInstallment;
            $totalAmount = round($baseAmount + $vatAmount, 2);

            PaymentSchedule::query()->create([
                'contract_id' => $contract->id,
                'installment_no' => $i,
                'due_date' => $startDate->copy()->addMonthsNoOverflow(($i - 1) * $monthStep)->toDateString(),
                'base_amount' => $baseAmount,
                'vat_amount' => $vatAmount,
                'total_amount' => $totalAmount,
                'paid_amount' => 0,
                'remaining_amount' => $totalAmount,
                'status' => PaymentScheduleStatus::Pending->value,
            ]);
        }
    }

    private function createManualPaymentSchedules(Contract $contract, array $schedules): void
    {
        $vatRate = (float) $contract->vat_rate;

        foreach ($schedules as $i => $row) {
            $total      = round((float) $row['amount'], 2);
            $base       = round($total / (1 + $vatRate / 100), 2);
            $vat        = round($total - $base, 2);

            PaymentSchedule::create([
                'contract_id'      => $contract->id,
                'installment_no'   => $i + 1,
                'due_date'         => $row['due_date'],
                'base_amount'      => $base,
                'vat_amount'       => $vat,
                'total_amount'     => $total,
                'paid_amount'      => 0,
                'remaining_amount' => $total,
                'status'           => PaymentScheduleStatus::Pending->value,
            ]);
        }

        // حدّث عدد الأقساط الفعلي في العقد
        $contract->update(['installments_count' => count($schedules)]);
    }

    private function saveContractPeriods(Contract $contract, array $periods): void
    {
        foreach ($periods as $i => $period) {
            ContractPeriod::create([
                'contract_id'         => $contract->id,
                'period_no'           => $i + 1,
                'duration_months'     => $period['duration_months'],
                'annual_amount'       => $period['annual_amount'],
                'increase_percentage' => $period['increase_percentage'],
            ]);
        }
    }

    private function createPaymentSchedulesFromPeriods(Contract $contract, array $periods): void
    {
        $installmentNo   = 1;
        $periodStartDate = Carbon::parse($contract->start_date);
        $monthStep       = $this->cycleMonths($contract->payment_cycle);
        $vatRate         = (float) $contract->vat_rate;

        foreach ($periods as $period) {
            $durationMonths    = (int) $period['duration_months'];
            $annualAmount      = (float) $period['annual_amount'];
            $periodTotal       = round($annualAmount * ($durationMonths / 12), 2);
            $periodInstallments = max(1, (int) floor($durationMonths / $monthStep));

            $baseInstallment = round($periodTotal / $periodInstallments, 2);

            for ($i = 1; $i <= $periodInstallments; $i++) {
                $baseAmount = $i === $periodInstallments
                    ? round($periodTotal - ($baseInstallment * ($periodInstallments - 1)), 2)
                    : $baseInstallment;
                $vatAmount   = round($baseAmount * ($vatRate / 100), 2);
                $totalAmount = round($baseAmount + $vatAmount, 2);

                PaymentSchedule::create([
                    'contract_id'     => $contract->id,
                    'installment_no'  => $installmentNo++,
                    'due_date'        => $periodStartDate->copy()->addMonthsNoOverflow(($i - 1) * $monthStep)->toDateString(),
                    'base_amount'     => $baseAmount,
                    'vat_amount'      => $vatAmount,
                    'total_amount'    => $totalAmount,
                    'paid_amount'     => 0,
                    'remaining_amount'=> $totalAmount,
                    'status'          => PaymentScheduleStatus::Pending->value,
                ]);
            }

            $periodStartDate->addMonthsNoOverflow($durationMonths);
        }
    }

    private function cycleMonths(string $cycle): int
    {
        return BillingCycle::months($cycle);
    }

    /**
     * contracts.code فريد في قاعدة البيانات، فالتصادم خطأ صريح لا
     * تكراراً صامتاً. كان اللاحق random_int(100, 999) مع طابع زمني
     * بالثانية: عقدان في الثانية نفسها يتصادمان باحتمال 1 من 900.
     * هذا ليس احتمالاً نظرياً — النمط نفسه في أكواد الدفعات تصادم
     * فعلاً في حزمة اختبارات هذا المشروع. Str::random(6) يُنزل
     * الاحتمال إلى 1 من ملياري حالة.
     */
    private function generateCode(): string
    {
        return 'CON-'.now()->format('Ymd-His').'-'.Str::upper(Str::random(6));
    }
}
