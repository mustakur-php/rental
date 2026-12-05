<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Models\User;
use App\Support\Api\TokenAbilities;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * إصدار الرموز وإلغاؤها.
 *
 * هذه النقطة هي السطح الحقيقي للهجوم في هذه المرحلة: كل ما عداها
 * يتطلّب رمزاً، وهذه تقبل كلمة مرور. فالكبح والتسجيل فيها ليسا زينة.
 */
class AuthController
{
    /** عمر الرمز: طويل يكفي لتطبيق جوّال، محدود يكفي ألّا يبقى للأبد */
    private const TOKEN_DAYS = 90;

    /** محاولات الدخول المسموحة قبل الحجب */
    private const MAX_ATTEMPTS = 5;

    private const LOCK_SECONDS = 900;

    public function login(Request $request)
    {
        $data = $request->validate([
            'email'       => ['required', 'email'],
            'password'    => ['required', 'string'],
            // اسم الجهاز إلزامي: رمزٌ بلا اسم لا يُعرف لاحقاً أيّ جهاز
            // هو، فلا يُلغى عند فقده إلا بإلغاء الرموز كلها.
            'device_name' => ['required', 'string', 'max:100'],
            'abilities'   => ['sometimes', 'array'],
            'abilities.*' => ['string'],
        ], [
            'device_name.required' => 'اسم الجهاز إلزامي.',
        ]);

        $key = $this->throttleKey($request, $data['email']);

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            // 429 لا 401: الفرق يُخبر العميل أن ينتظر لا أن يُعيد الإدخال
            return response()->json([
                'message'     => "محاولات كثيرة. انتظر {$seconds} ثانية.",
                'retry_after' => $seconds,
            ], 429);
        }

        $user = User::where('email', $data['email'])->first();

        // فحصٌ واحد للاثنين: التمييز بين «بريد غير موجود» و«كلمة مرور
        // خاطئة» يُسلّم المهاجم قائمة الحسابات القائمة. و Hash::check
        // على تلبيدةٍ وهمية يُبقي الزمن متقارباً فلا يُستدلّ بالفارق.
        $ok = $user
            ? Hash::check($data['password'], $user->password)
            : Hash::check($data['password'], '$2y$12$'.str_repeat('0', 53));

        if (! $ok) {
            RateLimiter::hit($key, self::LOCK_SECONDS);

            activity('auth')
                ->withProperties([
                    'email' => $data['email'],
                    'ip'    => $request->ip(),
                    'agent' => substr((string) $request->userAgent(), 0, 200),
                ])
                ->log('محاولة دخول فاشلة إلى الـ API');

            throw ValidationException::withMessages([
                'email' => 'بيانات الدخول غير صحيحة.',
            ]);
        }

        // التعطيل يسري على الدخول كما يسري على الطلب: الحساب المعطَّل
        // لا يُصدر له رمزٌ جديد.
        if (! $user->isActive()) {
            RateLimiter::hit($key, self::LOCK_SECONDS);

            activity('auth')
                ->performedOn($user)
                ->withProperties(['ip' => $request->ip()])
                ->log('محاولة دخول إلى الـ API بحساب معطَّل');

            return response()->json(['message' => 'الحساب معطَّل.'], 403);
        }

        $abilities = TokenAbilities::resolve($user, $data['abilities'] ?? null);

        RateLimiter::clear($key);

        $token = $user->createToken(
            $data['device_name'],
            $abilities,
            now()->addDays(self::TOKEN_DAYS)
        );

        $user->forceFill(['last_login_at' => now()])->saveQuietly();

        activity('auth')
            ->performedOn($user)
            ->withProperties([
                'device'    => $data['device_name'],
                'abilities' => $abilities,
                'ip'        => $request->ip(),
            ])
            ->log('إصدار رمز API');

        return response()->json([
            // النصّ الصريح يُعاد مرةً واحدة ولا يُخزَّن: هذه فرصته الوحيدة
            'token'      => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            // القدرات معروضة صراحةً: العميل الذي لم يطلبها يرى ما مُنح
            // فعلاً، فلا يبني على ظنّ أنه يملك الكتابة.
            'abilities'  => $abilities,
            'user'       => [
                'id'          => $user->id,
                'name'        => $user->name,
                'email'       => $user->email,
                'roles'       => $user->getRoleNames(),
                'permissions' => TokenAbilities::grantableTo($user),
            ],
        ], 201);
    }

    /** يُلغي الرمز المستعمل في هذا الطلب وحده، لا رموز الأجهزة الأخرى */
    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'تم إلغاء الرمز.']);
    }

    public function me(Request $request)
    {
        $user  = $request->user();
        $token = $user->currentAccessToken();

        return response()->json([
            'id'          => $user->id,
            'name'        => $user->name,
            'email'       => $user->email,
            'status'      => $user->status,
            'roles'       => $user->getRoleNames(),
            'permissions' => TokenAbilities::grantableTo($user),
            'token'       => [
                'name'       => $token?->name,
                'abilities'  => $token?->abilities ?? [],
                'expires_at' => $token?->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /** الكبح بالبريد والعنوان معاً: لا يُحجب حسابٌ بمحاولات من عنوان آخر */
    private function throttleKey(Request $request, string $email): string
    {
        return 'api-login:'.sha1(mb_strtolower($email).'|'.$request->ip());
    }
}
