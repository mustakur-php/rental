<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * التفويض في الـ API: قدرةٌ في الرمز وصلاحيةٌ في الدور، معاً.
 *
 * middleware الصلاحيات من Spatie يفحص الدور وحده، فيصير الرمز بقوة
 * صاحبه كاملةً ويسقط معنى القدرات. وSanctum يفحص القدرة وحدها، فيبقى
 * رمزٌ صدر أمس عاملاً بعد سحب الصلاحية اليوم. فالفحصان لازمان:
 *
 *   الصلاحية = الحدّ الأعلى، تُقرأ لحظة الطلب فتسري فوراً.
 *   القدرة   = تضييقٌ اختياري دون ذلك الحدّ، يُثبَّت في الرمز.
 *
 * ولا يُستعمل tokenCan وحده لسببٍ ثانٍ: قدرة '*' تُرضيه دائماً. ولذلك
 * لا تُخزَّن '*' قدرةً أصلاً (TokenAbilities)، لكن الفحص المزدوج يبقى
 * الحارس لو دخلت من مسارٍ آخر.
 */
class EnsureApiPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if (! $user) {
            return response()->json(['message' => 'غير مُوثَّق.'], 401);
        }

        // الحساب المعطَّل: رمزه قد يكون قائماً، والتعطيل يجب أن يسري
        // فوراً لا عند انتهاء الرمز.
        if (! $user->isActive()) {
            return response()->json(['message' => 'الحساب معطَّل.'], 403);
        }

        if (! $user->can($permission)) {
            return response()->json([
                'message'    => 'الدور لا يملك هذه الصلاحية.',
                'permission' => $permission,
            ], 403);
        }

        $token = $user->currentAccessToken();

        // لا رمز: جلسةٌ من المتصفّح على مسار API. الصلاحية كافية حينها،
        // فلا قدرةَ تُفحص.
        if ($token && ! $token->can($permission)) {
            return response()->json([
                'message'    => 'الرمز لا يملك هذه القدرة.',
                'permission' => $permission,
            ], 403);
        }

        return $next($request);
    }
}
