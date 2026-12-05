<?php

namespace App\Domains\Property\Actions;

use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Enums\PaymentMethod;
use App\Support\Api\IdempotencyKey;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * تسجيل دفعة مالك.
 *
 * كان هذا المنطق داخل LeaseSchedulesIndex — أي داخل طبقة العرض — بينما
 * نظيره للمستأجرين في فعلٍ منذ البداية. ونفس المفهوم بمعماريتين هو ما
 * رصده ARC-06، وأثره هنا عمليٌّ لا جمالي: كل حارسٍ يُضاف لأحد المسارين
 * يجب أن يُضاف للآخر بيدٍ ثانية، ومن ينسى لا يُنبَّه. وقد وقع ذلك فعلاً
 * في FIN-09: حصر مفردة طرق الدفع وُضع في الفعل أولاً، ولم يكن لمسار
 * الملاك فعلٌ يرثه — فاحتاج حارساً ثانياً في التريت.
 *
 * ودفعة المالك ليست دفعةَ مستأجر بصياغةٍ أخرى، فلا يُجمعان في فعلٍ واحد:
 * لا صفّ في جدول payments لها، والسداد يُسجَّل بتعديل القسط نفسه. ومعنى
 * ذلك أن reference_number يُستبدل مع كل دفعة جزئية ولا يبقى أثرٌ لحوالةٍ
 * سابقة — نقصٌ بنيويّ قائم، لا يُصلحه الاستخراج ولا يُخفيه.
 */
class RegisterLeasePaymentAction
{
    public function execute(array $data): PropertyLeaseSchedule
    {
        return DB::transaction(function () use ($data) {
            $schedule = PropertyLeaseSchedule::query()
                ->lockForUpdate()
                ->findOrFail($data['property_lease_schedule_id']);

            // الحصر في الفعل كما في نظيره (FIN-09): الفعل هو الحدّ الذي
            // تمرّ به كل كتابة — الشاشة والـ API معاً. وقاعدةُ تحقّقٍ في
            // كومبوننت لا تحمي مساراً لا يمرّ به.
            if (! in_array($data['payment_method'] ?? null, PaymentMethod::values(), true)) {
                throw ValidationException::withMessages([
                    'payment_method' => 'طريقة الدفع غير معتمدة.',
                ]);
            }

            $amount = (float) $data['amount'];

            if ($amount <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ يجب أن يكون أكبر من صفر.',
                ]);
            }

            if ($amount > (float) $schedule->remaining_amount) {
                throw ValidationException::withMessages([
                    'amount' => 'المبلغ أكبر من المبلغ المتبقي.',
                ]);
            }

            $paidAmount = round((float) $schedule->paid_amount + $amount, 2);
            $remainingAmount = round(max((float) $schedule->amount - $paidAmount, 0), 2);

            $schedule->update([
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'paid_at' => $remainingAmount <= 0 ? ($data['paid_at'] ?? now()->toDateString()) : null,
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?: null,
                'notes' => ($data['notes'] ?? null) ?: null,
                'status' => $remainingAmount <= 0 ? 'paid' : 'partial',
            ]);

            IdempotencyKey::remember($data['idempotency_key'] ?? null, $schedule, $data['user_id'] ?? null);

            return $schedule;
        });
    }
}
