<?php

namespace App\Support\Api;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Validation\ValidationException;

/**
 * قدرات الرمز: مفردةٌ واحدة مع الصلاحيات، لا جدول ترجمة بينهما.
 *
 * قدرة الرمز تُكتب بنفس نصّ الصلاحية ('payments.view')، فلا يوجد
 * تخطيطٌ يتباعد عن الصلاحيات حين تُضاف صلاحية جديدة. وهذا ليس تبسيطاً
 * فحسب: جدول الترجمة هو بالضبط الموضع الذي تُنسى فيه الصلاحية الجديدة
 * فتصير متاحةً للرمز بلا قصد، أو محجوبةً عنه بلا سبب.
 *
 * والتفويض يتطلّب الاثنين معاً — قدرةً في الرمز وصلاحيةً في الدور لحظة
 * الطلب (EnsureApiPermission). ومعنى ذلك شيئان:
 *
 *  ١ — سحب صلاحية من موظف يُضيّق كل رموزه القائمة فوراً، بلا أن يُبحث
 *      عنها ويُلغى كلٌّ منها. الصلاحية هي الحدّ الأعلى دائماً.
 *  ٢ — رمز جوّال مفقود يمكن أن يكون قراءةً فقط ولو كان صاحبه مديراً،
 *      فسرقة الجهاز لا تساوي سرقة كلمة المرور.
 */
final class TokenAbilities
{
    /**
     * ما يُمنح حين لا يطلب العميل قدراتٍ بعينها.
     *
     * القراءة وحدها، لا كل ما يملكه الموظف: الإفراط بالافتراض يجعل
     * التضييق اختيارياً — وأكثر العملاء لا يختار. ومرحلة الـ API الأولى
     * قراءةٌ فقط أصلاً، فمن يحتاج الكتابة غداً يطلبها صراحةً.
     */
    public static function readOnlyFor(User $user): array
    {
        return array_values(array_filter(
            self::grantableTo($user),
            fn (string $ability) => str_ends_with($ability, '.view')
        ));
    }

    /**
     * كل ما يصلح أن يُمنح لرمز هذا الموظف: صلاحياته الفعلية، مبسوطةً.
     *
     * مدير النظام يأخذ '*' في البذرة لكنه لا يُخزَّن قدرةً: '*' في
     * Sanctum تعني «كل شيء إلى الأبد»، فيبقى الرمز كامل القوة ولو ضُيّق
     * الدور بعده. فنبسطها إلى أسماء محدَّدة كي يبقى التقاطع ذا معنى.
     */
    public static function grantableTo(User $user): array
    {
        $declared = RolePermissionSeeder::allPermissions();

        $held = $user->getAllPermissions()->pluck('name')->all();

        // الترتيب من القائمة المعلَنة لا من قاعدة البيانات: مخرَجٌ ثابت
        // يجعل الاختبار والمقارنة ممكنين.
        return array_values(array_intersect($declared, $held));
    }

    /**
     * يتحقّق أن المطلوب لا يتجاوز ما يملكه الموظف، ويُعيد ما يُمنح.
     *
     * @param  array<int,string>|null  $requested  null يعني «الافتراض»
     * @throws ValidationException
     */
    public static function resolve(User $user, ?array $requested): array
    {
        $grantable = self::grantableTo($user);

        if ($requested === null) {
            return self::readOnlyFor($user);
        }

        $requested = array_values(array_unique(array_map('strval', $requested)));

        if ($requested === []) {
            throw ValidationException::withMessages([
                'abilities' => 'لا قدرات مطلوبة — رمزٌ بلا قدرة لا يفعل شيئاً.',
            ]);
        }

        // الرفض يُسمّي المرفوض: «غير مسموح» بلا تحديد يجعل العميل
        // يُجرّب القدرات واحدةً واحدة.
        $beyond = array_values(array_diff($requested, $grantable));

        if ($beyond !== []) {
            throw ValidationException::withMessages([
                'abilities' => 'قدرات تتجاوز صلاحيات هذا الحساب: '.implode(', ', $beyond),
            ]);
        }

        return $requested;
    }
}
