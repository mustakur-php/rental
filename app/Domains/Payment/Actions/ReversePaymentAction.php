<?php

namespace App\Domains\Payment\Actions;

use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Enums\PaymentStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * تصحيح دفعة مسجَّلة بقيد معاكس (FIN-08).
 *
 * لم يكن في النظام أي مسار لإلغاء دفعة أو تصحيحها: خطأ إدخال واحد
 * دائم. و PaymentStatus::Cancelled كانت معرَّفة وغير منفَّذة، ومعها
 * ملاحظة todo تقول إن الإلغاء يلزمه تحديث paid_amount و
 * remaining_amount على القسط — وهذا جوهر المسألة: الدفعة لا تعيش وحدها.
 *
 * قرار المستخدم: قيد معاكس لا إلغاء. الدفعة الأصل تبقى كما سُجِّلت
 * وتصير Reversed، ويُضاف صفٌّ Reversal بمبلغ سالب يشير إليها. فمن
 * يراجع السجل يرى ما سُجِّل ومتى صُحِّح ولماذا.
 *
 * ولا يُعكَس جزءٌ من دفعة: تصحيح المبلغ هو عكسُ الدفعة كاملةً ثم
 * تسجيلُ الصحيحة. وهذا ما يجعل السجل مقروءاً — عكسٌ جزئي يُنتج
 * صفوفاً لا يُعرف من أيّها الصحيح.
 *
 * ولا يُحسب أثر العكس على القسط هنا: تُنادى
 * PaymentSchedule::refreshPaymentStatus() وهي القاعدة المعتمدة في
 * النظام، وتشتقّ المدفوع من مجموع الدفعات ذات الحالة registered. وهذا
 * بالضبط ما يجعل القيد المعاكس أنظف من الإلغاء: الأصل يخرج من المجموع
 * (صار Reversed) ونقيضه يخرج منه (صار Reversal)، فيعود الرقم صحيحاً
 * بلا قاعدةٍ ثانية تُكتب هنا وتتباعد عن الأصل لاحقاً. وهي أيضاً ما
 * يُعيد حالة «متأخر» لقسطٍ انقضت فترة سماحه، فلا يُخفي التصحيحُ ديناً.
 */
class ReversePaymentAction
{
    /**
     * @return Payment القيد المعاكس
     *
     * @throws ValidationException إن كانت الدفعة معكوسة سلفاً أو كانت هي قيداً معاكساً
     */
    public function execute(int $paymentId, string $reason): Payment
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'سبب التصحيح إلزامي.',
            ]);
        }

        return DB::transaction(function () use ($paymentId, $reason) {
            // القفل على الدفعة والقسط معاً: طلبان متوازيان يعكسان
            // الدفعة نفسها كانا سيخصمان مبلغها مرتين من القسط.
            $payment = Payment::query()->lockForUpdate()->findOrFail($paymentId);

            if ($payment->status !== PaymentStatus::Registered) {
                throw ValidationException::withMessages([
                    'reason' => $payment->status === PaymentStatus::Reversal
                        ? 'هذا قيد تصحيح ولا يُعكَس.'
                        : 'هذه الدفعة مُصحَّحة سلفاً.',
                ]);
            }

            $schedule = PaymentSchedule::query()
                ->lockForUpdate()
                ->findOrFail($payment->payment_schedule_id);

            $reversal = Payment::query()->create([
                'code'                => $this->generateCode(),
                'contract_id'         => $payment->contract_id,
                'payment_schedule_id' => $payment->payment_schedule_id,
                'reverses_payment_id' => $payment->id,
                'tenant_id'           => $payment->tenant_id,
                'unit_id'             => $payment->unit_id,
                'property_id'         => $payment->property_id,
                // سالب: القيد المعاكس مبلغٌ مضادّ لا علامةٌ على صفّ
                'amount'              => -(float) $payment->amount,
                'payment_date'        => now()->toDateString(),
                // يُنسَخ كما هو ولا يمرّ على حصر PaymentMethod (FIN-09)، وهذا
                // متعمَّد: القيد المعاكس يصف دفعةً وقعت فعلاً. فلو أُجبر على
                // طريقةٍ معتمدة لصار تصحيحُ شيكٍ قديم ظاهراً حوالةً بنكية —
                // أي تزييفٌ للواقعة التي يُصحّحها.
                'method'              => $payment->method,
                'reference_number'    => $payment->reference_number,
                'notes'               => 'قيد تصحيح للدفعة '.$payment->code,
                'reversal_reason'     => $reason,
                'status'              => PaymentStatus::Reversal->value,
            ]);

            $payment->update(['status' => PaymentStatus::Reversed->value]);

            $schedule->refreshPaymentStatus();

            return $reversal;
        });
    }

    private function generateCode(): string
    {
        return 'REV-'.now()->format('Ymd-His').'-'.Str::upper(Str::random(6));
    }
}
