<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Enums\PaymentMethod;
use App\Enums\PaymentScheduleStatus;
use App\Enums\PaymentStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegisterPaymentAction
{
    public function execute(array $data): Payment
    {
        $payment = DB::transaction(function () use ($data) {
            $schedule = PaymentSchedule::query()
                ->with(['contract.unit.property', 'contract.tenant'])
                ->lockForUpdate()
                ->findOrFail($data['payment_schedule_id']);

            $amount = (float) $data['amount'];

            // الحصر هنا لا في الواجهة وحدها (FIN-09): الفعل هو الحدّ الذي
            // تمرّ به كل كتابة — الشاشة اليوم، والـ API غداً. وقاعدة تحقّقٍ
            // في كومبوننت لا تحمي مساراً لا يمرّ به.
            if (! in_array($data['payment_method'] ?? null, PaymentMethod::values(), true)) {
                throw ValidationException::withMessages([
                    'payment_method' => 'طريقة الدفع غير معتمدة.',
                ]);
            }

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ يجب أن يكون أكبر من صفر.',
                ]);
            }

            if ($amount > (float) $schedule->remaining_amount) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ أكبر من المبلغ المتبقي على الاستحقاق.',
                ]);
            }

            $contract = $schedule->contract;
            $unit     = $contract->unit;

            $payment = Payment::query()->create([
                'code'                => $this->generateCode(),
                // null من الشاشة، وتلبيدةٌ من الـ API. القيد الفريد في
                // قاعدة البيانات يسمح بأي عدد من NULL، فالشاشة لا تتأثر.
                'idempotency_key'     => $data['idempotency_key'] ?? null,
                'contract_id'         => $contract->id,
                'payment_schedule_id' => $schedule->id,
                'tenant_id'           => $contract->tenant_id,
                'unit_id'             => $contract->unit_id,
                'property_id'         => $unit?->property_id,
                'amount'              => $amount,
                'payment_date'        => $data['paid_at'],
                'method'              => $data['payment_method'],
                'reference_number'    => $data['reference_number'] ?? null,
                'notes'               => $data['notes'] ?? null,
                'status'              => PaymentStatus::Registered->value,
            ]);

            $paidAmount      = round((float) $schedule->paid_amount + $amount, 2);
            $remainingAmount = round(max((float) $schedule->total_amount - $paidAmount, 0), 2);

            $schedule->update([
                'paid_amount'      => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'paid_at'          => $remainingAmount <= 0 ? ($data['paid_at'] ?? now()->toDateString()) : null,
                'status'           => $remainingAmount <= 0
                    ? PaymentScheduleStatus::Paid->value
                    : PaymentScheduleStatus::Partial->value,
            ]);

            return $payment;
        });

        return $payment;
    }

    /**
     * كان اللاحق `random_int(100, 999)` مع طابع زمني بالثانية، أي احتمال تصادم
     * ~1/900 لدفعتين في الثانية نفسها. والعمود فريد في قاعدة البيانات، فالتصادم
     * كان يرفض الدفعة بخطأ أمام المستخدم — وقد وقع فعلاً في حزمة الاختبارات.
     */
    private function generateCode(): string
    {
        return 'PAY-'.now()->format('Ymd-His').'-'.Str::upper(Str::random(6));
    }
}
