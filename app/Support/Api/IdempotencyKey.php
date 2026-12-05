<?php

namespace App\Support\Api;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * مفتاح منع تكرار: يُسجَّل داخل معاملة الكتابة نفسها.
 *
 * داخل المعاملة لا قبلها: لو سُجّل قبلها ثم فشلت الكتابة لبقي المفتاح
 * محجوزاً، فإعادةُ المحاولة المشروعة — وهي ما يفعله الجوّال بعد انقطاع —
 * تُقابَل بـ «سبق تنفيذه» ولا دفعةَ في الجدول. المال يضيع بالصمت لا
 * بالخطأ، وهو أسوأ الأعطال.
 *
 * @property string $key
 */
class IdempotencyKey extends Model
{
    protected $table = 'idempotency_keys';

    protected $fillable = ['key', 'user_id', 'subject_type', 'subject_id'];

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * يربط المفتاح بصاحبه: «invoice-1» من موظفَين مختلفَين طلبان
     * مختلفان، ولو خُزّن خاماً لأعاد أحدهما نتيجةَ الآخر — على سجلٍّ قد
     * لا يملك حتى رؤيته.
     */
    public static function scopedFor(User $user, string $clientKey): string
    {
        return hash('sha256', $user->id.'|'.$clientKey);
    }

    /** الكيان الذي أنتجه الطلب الأصلي، أو null إن حُذف بعده */
    public static function subjectFor(string $key): ?Model
    {
        return static::where('key', $key)->first()?->subject;
    }

    /** يُسجّل المفتاح لكيانٍ ما. يُرمى QueryException إن سبق تسجيله. */
    public static function remember(?string $key, Model $subject, ?int $userId = null): void
    {
        if ($key === null) {
            return;
        }

        static::create([
            'key' => $key,
            'user_id' => $userId,
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
        ]);
    }
}
