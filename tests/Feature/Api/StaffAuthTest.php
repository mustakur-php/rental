<?php

namespace Tests\Feature\Api;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * إصدار رموز الـ API وإلغاؤها.
 *
 * نقطة الدخول هي السطح الحقيقي للهجوم في هذه المرحلة: كل ما عداها
 * يتطلّب رمزاً، وهذه تقبل كلمة مرور. فتُختبر كما تُختبر البوابة لا
 * كما يُختبر حقلٌ في نموذج.
 *
 * والرموز هنا حقيقية تمرّ على الطبقة كلها (Bearer في الترويسة) لا
 * Sanctum::actingAs: المحاكاة تُثبت أن المتحكّم يعمل، ولا تُثبت أن
 * القدرة تُفحص فعلاً ولا أن الرمز المنتهي يُرفض.
 */
class StaffAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePermissionsExist();
        RateLimiter::clear('');
    }

    // ─── الدخول ──────────────────────────────────────

    public function test_a_valid_login_returns_a_token(): void
    {
        $this->userWith(['properties.view']);

        $response = $this->postJson('/api/v1/staff/login', [
            'email'       => 'staff@example.com',
            'password'    => 'secret-password',
            'device_name' => 'جوّال أحمد',
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['token', 'expires_at', 'abilities', 'user' => ['id', 'name', 'email', 'roles', 'permissions']]);

        $this->assertNotEmpty($response->json('token'));
        $this->assertDatabaseHas('personal_access_tokens', ['name' => 'جوّال أحمد']);
    }

    public function test_the_token_expires_rather_than_living_forever(): void
    {
        $this->userWith(['properties.view']);

        $expires = $this->login()->json('expires_at');

        $this->assertNotNull($expires, 'رمزٌ بلا انتهاء يبقى صالحاً إلى الأبد');
        $this->assertTrue(now()->lt($expires));
    }

    public function test_an_expired_token_is_refused(): void
    {
        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('قديم', ['properties.view'], now()->subDay());

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/me')
            ->assertUnauthorized();
    }

    public function test_a_wrong_password_is_refused(): void
    {
        $this->userWith(['properties.view']);

        $this->postJson('/api/v1/staff/login', [
            'email'       => 'staff@example.com',
            'password'    => 'wrong',
            'device_name' => 'جوّال',
        ])->assertStatus(422)->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_an_unknown_email_is_refused_the_same_way_as_a_wrong_password(): void
    {
        // التمييز بين الاثنين يُسلّم المهاجم قائمة الحسابات القائمة:
        // «البريد غير موجود» تعني أن غيره موجود.
        $this->userWith(['properties.view']);

        $wrongPassword = $this->postJson('/api/v1/staff/login', [
            'email' => 'staff@example.com', 'password' => 'wrong', 'device_name' => 'ج',
        ]);

        $unknownEmail = $this->postJson('/api/v1/staff/login', [
            'email' => 'nobody@example.com', 'password' => 'wrong', 'device_name' => 'ج',
        ]);

        $this->assertSame($wrongPassword->status(), $unknownEmail->status());
        $this->assertSame(
            $wrongPassword->json('errors.email'),
            $unknownEmail->json('errors.email'),
            'الرسالتان مختلفتان — فالمهاجم يعرف أيّ بريد قائم'
        );
    }

    public function test_a_failed_attempt_is_recorded(): void
    {
        $this->userWith(['properties.view']);

        $this->postJson('/api/v1/staff/login', [
            'email' => 'staff@example.com', 'password' => 'wrong', 'device_name' => 'ج',
        ]);

        $this->assertDatabaseHas('activity_log', [
            'log_name'    => 'auth',
            'description' => 'محاولة دخول فاشلة إلى الـ API',
        ]);
    }

    public function test_repeated_failures_are_throttled(): void
    {
        // بلا كبح تُجرَّب كلمات المرور بلا حدّ، وكلمةٌ ضعيفة واحدة تكفي.
        $this->userWith(['properties.view']);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/v1/staff/login', [
                'email' => 'staff@example.com', 'password' => 'wrong', 'device_name' => 'ج',
            ])->assertStatus(422);
        }

        $blocked = $this->postJson('/api/v1/staff/login', [
            'email' => 'staff@example.com', 'password' => 'wrong', 'device_name' => 'ج',
        ]);

        $blocked->assertStatus(429)->assertJsonStructure(['message', 'retry_after']);
    }

    public function test_the_throttle_does_not_block_the_correct_password_of_another_account(): void
    {
        // الكبح بالبريد والعنوان معاً: لو كان بالعنوان وحده لحجب مهاجمٌ
        // كل موظفي المكتب بمحاولاته على حساب واحد.
        $this->userWith(['properties.view']);
        $this->userWith(['properties.view'], 'other@example.com');

        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/v1/staff/login', [
                'email' => 'staff@example.com', 'password' => 'wrong', 'device_name' => 'ج',
            ]);
        }

        $this->postJson('/api/v1/staff/login', [
            'email' => 'other@example.com', 'password' => 'secret-password', 'device_name' => 'ج',
        ])->assertCreated();
    }

    public function test_an_inactive_account_cannot_log_in(): void
    {
        $user = $this->userWith(['properties.view']);
        $user->update(['status' => 'inactive']);

        $this->postJson('/api/v1/staff/login', [
            'email' => 'staff@example.com', 'password' => 'secret-password', 'device_name' => 'ج',
        ])->assertForbidden();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_the_device_name_is_required(): void
    {
        // رمزٌ بلا اسم لا يُعرف أيّ جهاز هو، فلا يُلغى عند فقده إلا
        // بإلغاء رموز الموظف كلها.
        $this->userWith(['properties.view']);

        $this->postJson('/api/v1/staff/login', [
            'email' => 'staff@example.com', 'password' => 'secret-password',
        ])->assertStatus(422)->assertJsonValidationErrors('device_name');
    }

    // ─── القدرات ─────────────────────────────────────

    public function test_the_default_abilities_are_read_only(): void
    {
        // الإفراط بالافتراض يجعل التضييق اختيارياً، وأكثر العملاء لا
        // يختار. فالافتراض قراءةٌ فقط ولو كان الموظف يملك الكتابة.
        $this->userWith(['properties.view', 'properties.create', 'payments.view', 'payments.edit']);

        $abilities = $this->login()->json('abilities');

        $this->assertContains('properties.view', $abilities);
        $this->assertContains('payments.view', $abilities);
        $this->assertNotContains('properties.create', $abilities);
        $this->assertNotContains('payments.edit', $abilities);
    }

    public function test_a_requested_subset_is_granted_as_asked(): void
    {
        $this->userWith(['properties.view', 'units.view', 'tenants.view']);

        $abilities = $this->login(['abilities' => ['properties.view']])->json('abilities');

        $this->assertSame(['properties.view'], $abilities);
    }

    public function test_abilities_beyond_the_permissions_are_refused_and_named(): void
    {
        // الرفض يُسمّي المرفوض: «غير مسموح» بلا تحديد يجعل العميل
        // يُجرّب القدرات واحدةً واحدة حتى يعرف.
        $this->userWith(['properties.view']);

        $response = $this->login(['abilities' => ['properties.view', 'payments.edit']]);

        $response->assertStatus(422)->assertJsonValidationErrors('abilities');
        $this->assertStringContainsString('payments.edit', $response->json('errors.abilities.0'));
    }

    public function test_an_empty_ability_list_is_refused(): void
    {
        $this->userWith(['properties.view']);

        $this->login(['abilities' => []])->assertStatus(422)->assertJsonValidationErrors('abilities');
    }

    public function test_a_super_admin_gets_concrete_abilities_not_a_wildcard(): void
    {
        // '*' في Sanctum تعني «كل شيء إلى الأبد»: يبقى الرمز كامل القوة
        // ولو ضُيّق الدور بعده، فيسقط معنى التقاطع كلّه.
        $user = $this->loginAsSuperAdmin();

        $token = $user->createToken('ج', \App\Support\Api\TokenAbilities::grantableTo($user));

        $this->assertNotContains('*', $token->accessToken->abilities);
        $this->assertContains('properties.view', $token->accessToken->abilities);
    }

    // ─── me و logout ─────────────────────────────────

    public function test_me_reports_the_token_abilities(): void
    {
        $user  = $this->userWith(['properties.view', 'units.view']);
        $token = $user->createToken('جوّال', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/me')
            ->assertOk()
            ->assertJsonPath('token.abilities', ['properties.view'])
            // الصلاحيات أوسع من القدرات، والتطبيق يحتاج أن يرى الفرق.
            // والترتيب من القائمة المعلَنة لا من قاعدة البيانات.
            ->assertJsonPath('permissions', ['properties.view', 'units.view']);
    }

    public function test_me_needs_no_permission_because_every_staff_member_may_know_who_they_are(): void
    {
        $user  = $this->userWith([]);
        $token = $user->createToken('ج', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/me')
            ->assertOk();
    }

    public function test_logout_revokes_only_the_token_that_was_used(): void
    {
        $user   = $this->userWith(['properties.view']);
        $phone  = $user->createToken('جوّال', ['properties.view']);
        $tablet = $user->createToken('لوحي', ['properties.view']);

        $this->apiAs($phone->plainTextToken)
            ->postJson('/api/v1/staff/logout')
            ->assertOk();

        $this->apiAs($phone->plainTextToken)->getJson('/api/v1/staff/me')->assertUnauthorized();

        // الجهاز الآخر لا يُطرد: إلغاء رمزٍ ليس خروجاً من كل الأجهزة
        $this->apiAs($tablet->plainTextToken)->getJson('/api/v1/staff/me')->assertOk();
    }

    public function test_no_token_means_unauthorized_not_forbidden(): void
    {
        $this->getJson('/api/v1/staff/me')->assertUnauthorized();
        $this->getJson('/api/v1/staff/properties')->assertUnauthorized();
    }

    // ─── التهيئة ─────────────────────────────────────

    /** @param array<int,string> $permissions */
    private function userWith(array $permissions, string $email = 'staff@example.com'): User
    {
        $role = Role::firstOrCreate(
            ['name' => 'role-'.md5($email.implode(',', $permissions)), 'guard_name' => 'web']
        );
        $role->syncPermissions(Permission::whereIn('name', $permissions)->get());

        $user = User::factory()->create([
            'email'    => $email,
            'password' => 'secret-password',
            'status'   => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function login(array $extra = [], string $email = 'staff@example.com')
    {
        return $this->postJson('/api/v1/staff/login', array_merge([
            'email'       => $email,
            'password'    => 'secret-password',
            'device_name' => 'جوّال',
        ], $extra));
    }
}
