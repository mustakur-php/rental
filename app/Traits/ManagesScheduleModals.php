<?php

namespace App\Traits;

use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Enums\PaymentMethod;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * مودال تسجيل الدفعة ومودال الملاحظة، لجداول الأقساط على اختلاف نوعها.
 *
 * كان هذا الكود مكرّراً حرفياً في ثلاثة كومبوننتات (جدول عقد المستأجر،
 * دفعات المستأجرين، دفعات الملاك) لا تختلف إلا في الموديل. التكرار هنا
 * ليس مسألة أناقة: قواعد التحقق ورسائلها المالية كانت في ثلاث نسخ،
 * فتصحيح قاعدة في واحدة يترك الأخريين تقبلان ما رفضته — وهو بالضبط ما
 * لا يُلاحظ حتى يظهر في الأرقام.
 *
 * الكومبوننت يُصرّح بموديله عبر scheduleModel()، وما عدا ذلك مشترك.
 */
trait ManagesScheduleModals
{
    // الحارس يأتي مع المودالات لا بجوارها: كومبوننت يستعمل هذا
    // التريت يحصل على requirePermission حتماً، فلا يبقى احتمال أن
    // يُنسى فيصير الفعل مكشوفاً بلا أن يظهر ذلك في أي سطر.
    use HasPermissionGuard;

    // ─── حالة مودال الدفعة ───────────────────────────
    public bool $showPaymentModal = false;
    public ?int $payingScheduleId = null;

    // ─── حالة مودال الملاحظة ─────────────────────────
    public bool   $showNoteModal  = false;
    public ?int   $noteScheduleId = null;
    public string $noteText       = '';

    public array $paymentForm = [
        'amount'           => '',
        'payment_method'   => PaymentMethod::BankTransfer->value,
        'paid_at'          => '',
        'reference_number' => '',
        'notes'            => '',
    ];

    /** @return class-string<\Illuminate\Database\Eloquent\Model> موديل القسط */
    abstract protected function scheduleModel(): string;

    protected function initPaymentForm(): void
    {
        $this->paymentForm['paid_at'] = now()->toDateString();
    }

    protected function findSchedule(?int $id)
    {
        return ($this->scheduleModel())::findOrFail($id);
    }

    // ─── مودال الدفعة ────────────────────────────────

    public function openPaymentModal(int $scheduleId): void
    {
        $schedule = $this->findSchedule($scheduleId);

        $this->resetValidation();
        $this->payingScheduleId = $schedule->id;
        $this->paymentForm = [
            'amount'           => $schedule->remaining_amount,
            'payment_method'   => PaymentMethod::BankTransfer->value,
            'paid_at'          => now()->toDateString(),
            'reference_number' => '',
            'notes'            => '',
        ];
        $this->showPaymentModal = true;
    }

    /** قواعد مالية واحدة لكل الجداول — لا ثلاث نسخ تتباعد */
    protected function validatePaymentForm(): void
    {
        $this->validate([
            'paymentForm.amount'           => ['required', 'numeric', 'min:0.01'],
            // كانت 'string' فحسب، فأي نصّ يُقبل (FIN-09). والحصر في التريت
            // يغطي الجداول الثلاثة — ومنها جدول الملاك الذي يكتب مباشرةً
            // بلا فعلٍ مالي يحرسه.
            'paymentForm.payment_method'   => ['required', Rule::in(PaymentMethod::values())],
            'paymentForm.paid_at'          => ['required', 'date'],
            'paymentForm.reference_number' => ['required', 'string', 'max:100'],
        ], [
            'paymentForm.amount.required'           => 'المبلغ إلزامي',
            'paymentForm.amount.min'                => 'المبلغ يجب أن يكون أكبر من صفر',
            'paymentForm.paid_at.required'          => 'تاريخ الدفع إلزامي',
            'paymentForm.reference_number.required' => 'رقم المرجع / الحوالة إلزامي',
            'paymentForm.reference_number.max'      => 'رقم المرجع يجب ألا يتجاوز 100 حرف',
        ]);
    }

    /**
     * المسار المشترك لأقساط المستأجرين: الفعل يملك المنطق المالي
     * والذرّية، وهنا نُعيد رسم مفاتيح أخطائه على حقول الواجهة.
     */
    protected function registerPaymentThroughAction(RegisterPaymentAction $action): void
    {
        try {
            $action->execute([
                'payment_schedule_id' => $this->payingScheduleId,
                'amount'              => $this->paymentForm['amount'],
                'payment_method'      => $this->paymentForm['payment_method'],
                'paid_at'             => $this->paymentForm['paid_at'],
                'reference_number'    => $this->paymentForm['reference_number'] ?: null,
                'notes'               => $this->paymentForm['notes'] ?: null,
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

    // ─── مودال الملاحظة ──────────────────────────────

    public function openNoteModal(int $scheduleId): void
    {
        $schedule = $this->findSchedule($scheduleId);

        $this->noteScheduleId = $schedule->id;
        $this->noteText       = $schedule->notes ?? '';
        $this->showNoteModal  = true;
    }

    /**
     * الملاحظة حقل مالي يُقرأ في التحصيل والمتابعة، لا تعليق تحرير:
     * «وعد بالدفع الخميس» أو «حُوّل على الحساب الآخر». وكان هذا الفعل
     * الوحيد في الجداول الثلاثة بلا حارس، فكل دور يملك payments.view
     * كان يكتب فيه — ومنهم viewer و property_manager.
     *
     * payments.edit معرَّفة في RolePermissionSeeder وممنوحة للمحاسب
     * ومحجوبة عنهما، فتوزيع الأدوار كان صحيحاً أصلاً والناقص الفحص.
     * وهي كانت الصلاحية الوحيدة في النظام المعلَنة بلا أي استخدام.
     */
    public function saveNote(): void
    {
        if (! $this->requirePermission('payments.edit')) {
            return;
        }

        $this->findSchedule($this->noteScheduleId)
            ->update(['notes' => trim($this->noteText) ?: null]);

        $this->showNoteModal = false;
        $this->dispatch('notify', message: 'تم حفظ الملاحظة');
    }
}
