<?php

namespace App\Rules;

use App\Domains\Tenant\Models\Tenant;
use App\Support\IdentifierHash;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * فرادة رقم هوية المستأجر، على البصمة لا على العمود.
 *
 * كانت القاعدة unique:tenants,national_id وهي تستعلم العمود نفسه.
 * بعد التشفير صار ذلك بلا معنى: كل تشفير للقيمة يُنتج نصاً مختلفاً،
 * فالقاعدة لا تجد تكراراً أبداً وتمرّ دائماً — عطبٌ صامت كان سيسمح
 * بمستأجرَين برقم هوية واحد بلا أي رسالة خطأ.
 *
 * تحفظ سلوك القاعدة السابقة بدقّة: تشمل المؤرشفين (فرقمهم ما زال
 * محجوزاً)، وتتخطّى القيمة الفارغة، وتستثني المستأجر نفسه عند التعديل.
 */
final class UniqueNationalId implements ValidationRule
{
    public function __construct(
        private readonly ?int $ignoreId = null,
    ) {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $hash = IdentifierHash::of(is_string($value) ? $value : null);

        if ($hash === null) {
            return;
        }

        $taken = Tenant::query()
            ->where('national_id_hash', $hash)
            ->when($this->ignoreId !== null, fn ($q) => $q->whereKeyNot($this->ignoreId))
            ->exists();

        if ($taken) {
            $fail('رقم الهوية مستخدم لمستأجر آخر.');
        }
    }
}
