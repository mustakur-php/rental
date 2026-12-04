<?php

namespace App\Domains\Contract\Actions;

use App\Domains\Contract\Data\TerminateContractData;
use App\Domains\Contract\Models\Contract;
use App\Enums\ContractStatus;
use App\Enums\PaymentScheduleStatus;
use App\Enums\UnitStatus;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * إنهاء عقد مستأجر: تحديث العقد، وتحرير الوحدة، وإلغاء الأقساط
 * المستقبلية دون المتأخرة.
 *
 * كان هذا المنطق داخل كومبوننت ContractIndex — ثلاث كتابات على ثلاثة
 * جداول في طبقة العرض. والإنشاء كان في CreateContractAction، فنفس
 * دورة حياة العقد كانت موزّعة على معماريتين: هذه بقية ARC-06 التي لم
 * يشملها نطاقه.
 *
 * ولهذا الاستخراج أثرٌ عملي لا تنظيميّ فقط: الإنهاء عملية سيحتاجها
 * أي مُنادٍ خارج المتصفح، ونقطة API لا تستطيع مناداة كومبوننت.
 */
final class TerminateContractAction
{
    /**
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException
     *         إن لم يكن العقد نشطاً أو كان مؤرشفاً
     */
    public function execute(int $contractId, TerminateContractData $data): Contract
    {
        // الشرطان جزء من العملية لا من الشاشة: عقدٌ مؤرشف أو غير نشط
        // لا يُنهى، ولو نادى الفعل مُنادٍ آخر.
        $contract = Contract::with('unit', 'paymentSchedules')
            ->notArchived()
            ->where('status', ContractStatus::Active->value)
            ->findOrFail($contractId);

        $terminationDate = Carbon::parse($data->date);

        // منتهي مبكراً إذا قبل تاريخ النهاية الأصلي، وإلا منتهي
        $newStatus = $terminationDate->lt($contract->end_date)
            ? ContractStatus::EarlyEnded
            : ContractStatus::Ended;

        // ثلاث كتابات على ثلاثة جداول: إمّا أن تتم كلها أو لا شيء منها.
        // بدون المعاملة، فشلٌ بعد الخطوة الأولى يترك عقداً منتهياً ووحدةً ما
        // زالت "مؤجّرة" فلا يمكن تأجيرها، وأقساطاً مستقبلية حيّة تولّد مطالبات
        // على مستأجر غادر.
        DB::transaction(function () use ($contract, $terminationDate, $newStatus, $data) {
            // 1) تحديث العقد
            $contract->update([
                'status'             => $newStatus->value,
                'termination_date'   => $terminationDate->toDateString(),
                'termination_reason' => $data->reason,
                'termination_notes'  => $data->notes,
            ]);

            // 2) تحرير الوحدة
            $contract->unit?->update(['status' => UnitStatus::Vacant->value]);

            // 3) إلغاء الأقساط المستقبلية فقط (due_date > تاريخ الإنهاء)
            //    الأقساط المتأخرة والجزئية التي مرّ تاريخها تبقى كـ"دين" على المستأجر
            $contract->paymentSchedules()
                ->whereIn('status', [
                    PaymentScheduleStatus::Pending->value,
                    PaymentScheduleStatus::NearDue->value,
                    PaymentScheduleStatus::Due->value,
                    PaymentScheduleStatus::Partial->value,
                ])
                ->where('due_date', '>', $terminationDate->toDateString())
                ->update([
                    'status'           => PaymentScheduleStatus::Cancelled->value,
                    'remaining_amount' => 0,
                ]);
        });

        return $contract->fresh();
    }
}
