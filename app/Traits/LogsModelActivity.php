<?php

namespace App\Traits;

use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Trait يُضاف للموديلات لتسجيل جميع التعديلات تلقائياً مع الفروقات.
 *
 * يُخصَّص بخاصيتين على الموديل: $activityLogName للاسم، و
 * $activitylogExcept لحقول تُستثنى من التسجيل. ولا يُجاوَز
 * getActivitylogOptions() في الموديل: الدالة تأتي من تريت لا من أب،
 * فتعريفها هناك يحجبها ولا يبقى ما ينادَى بـ parent::.
 *
 * الاستثناء ليس تفصيلاً تجميلياً: الحقل المشفَّر في قاعدة البيانات
 * يصل هذا المسجّل بعد أن يفكّ Eloquent تشفيره، فيُكتب بنص صريح في
 * activity_log — جدولٍ غير مشفَّر يُعرَض في شاشة سجل الحركات. أي
 * حقل حسّاس يُشفَّر يجب أن يُدرَج في $activitylogExcept معه.
 */
trait LogsModelActivity
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logExcept($this->activitylogExcept ?? [])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName($this->activityLogName ?? class_basename(static::class))
            ->setDescriptionForEvent(fn (string $event) => match ($event) {
                'created' => 'تم الإنشاء',
                'updated' => 'تم التعديل',
                'deleted' => 'تم الحذف',
                default   => $event,
            });
    }
}
