<?php

namespace Tests\Feature\Account;

use App\Livewire\Account\MyDevices;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * شاشة «أجهزتي»: عرض رموز المستخدم نفسه وإبطالها.
 *
 * الاختبار الأهمّ هنا ليس أن الإبطال يعمل — بل أن معرّف الرمز الآتي من
 * المتصفح لا يُصدَّق. المكوّن يستقبل عدداً صحيحاً من العميل، ومن يستطيع
 * فتح الصفحة يستطيع إرسال أي عدد. فالحارس يجب أن يكون على الإبطال نفسه
 * لا على الاستعلام الذي يبني الجدول.
 */
class MyDevicesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePermissionsExist();
    }

    // ─── العرض ───────────────────────────────────────

    public function test_the_page_shows_my_own_tokens(): void
    {
        $user = $this->userWith(['properties.view']);
        $user->createToken('جوّال أحمد', ['properties.view']);

        Livewire::actingAs($user)->test(MyDevices::class)
            ->assertSee('جوّال أحمد');
    }

    public function test_the_page_does_not_show_another_users_tokens(): void
    {
        $mine = $this->userWith(['properties.view']);
        $stranger = $this->userWith(['properties.view'], 'other@example.com');

        $stranger->createToken('جوّال الغريب', ['properties.view']);

        Livewire::actingAs($mine)->test(MyDevices::class)
            ->assertDontSee('جوّال الغريب');
    }

    public function test_the_page_opens_for_a_staff_member_with_no_permissions_at_all(): void
    {
        // أهمّ من أن تعمل الصفحة: ألّا تُحجب. موظفٌ ضُيّق دوره إلى الصفر
        // لا بدّ أن يبقى قادراً على إبطال جهازه المفقود.
        $user = $this->userWith([]);
        $user->createToken('جوّال مفقود', ['properties.view']);

        $this->actingAs($user)->get('/my-devices')
            ->assertOk()
            ->assertSee('جوّال مفقود');
    }

    public function test_an_expired_token_is_marked_rather_than_hidden(): void
    {
        // الإخفاء يجعل المستخدم يظن أن الجهاز أُبطل وهو ما زال في الجدول.
        $user = $this->userWith(['properties.view']);
        $token = $user->createToken('جوّال قديم', ['properties.view'], now()->subDay());

        Livewire::actingAs($user)->test(MyDevices::class)
            ->assertSee('جوّال قديم')
            ->assertSee('إبطاله تنظيفٌ لا حماية');

        $this->assertNotNull($token->accessToken->expires_at);
    }

    public function test_a_read_only_token_is_distinguished_from_one_that_writes(): void
    {
        $user = $this->userWith(['properties.view', 'properties.create']);

        $user->createToken('قارئ', ['properties.view']);

        Livewire::actingAs($user)->test(MyDevices::class)
            ->assertSee('قراءة فقط');
    }

    public function test_an_ability_whose_permission_was_revoked_is_shown_as_ineffective(): void
    {
        // القدرة تبقى مخزّنةً في الرمز بعد سحب الصلاحية، والواجهة تُقاطع
        // الاثنين لحظة الطلب فلا تعمل. وعرض المخزون وحده يجعل المستخدم
        // يظن أن جهازه يكتب وهو لا يكتب.
        $user = $this->userWith(['properties.view', 'properties.create']);
        $user->createToken('جوّال', ['properties.view', 'properties.create']);

        $role = $user->roles->first();
        $role->syncPermissions(Permission::whereIn('name', ['properties.view'])->get());
        $user->unsetRelation('roles')->unsetRelation('permissions');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Livewire::actingAs($user)->test(MyDevices::class)
            ->assertSee('غير نافذة');
    }

    public function test_a_user_with_no_tokens_sees_an_empty_state_not_a_broken_table(): void
    {
        $user = $this->userWith(['properties.view']);

        Livewire::actingAs($user)->test(MyDevices::class)
            ->assertSee('لا أجهزة مسجّلة')
            ->assertDontSee('إبطال كل الأجهزة');
    }

    // ─── الإبطال ─────────────────────────────────────

    public function test_revoking_my_token_deletes_it(): void
    {
        $user = $this->userWith(['properties.view']);
        $token = $user->createToken('جوّال أحمد', ['properties.view']);
        $id = $token->accessToken->id;

        Livewire::actingAs($user)->test(MyDevices::class)
            ->call('revoke', $id)
            ->assertDispatched('notify');

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $id]);
    }

    public function test_the_revoked_token_stops_working_on_the_api(): void
    {
        // الحذف من الجدول ليس الغرض — الغرض أن الجهاز لا يعود يقرأ.
        $user = $this->userWith(['properties.view']);
        $token = $user->createToken('جوّال أحمد', ['properties.view']);

        $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/me')->assertOk();

        Livewire::actingAs($user)->test(MyDevices::class)
            ->call('revoke', $token->accessToken->id);

        $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/me')->assertUnauthorized();
    }

    public function test_revoking_another_users_token_is_refused_and_changes_nothing(): void
    {
        // ‼ الاختبار الذي تقوم عليه الشاشة كلها: المعرّف يأتي من المتصفح.
        $mine = $this->userWith(['properties.view']);
        $stranger = $this->userWith(['properties.view'], 'other@example.com');

        $victim = $stranger->createToken('جوّال الغريب', ['properties.view']);
        $id = $victim->accessToken->id;

        Livewire::actingAs($mine)->test(MyDevices::class)
            ->call('revoke', $id)
            ->assertDispatched('notify', message: 'الرمز غير موجود');

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $id]);

        // وما زال يعمل: الحذف لم يحدث، لا أنه حدث ثم أُعيد
        $this->apiAs($victim->plainTextToken)->getJson('/api/v1/staff/me')->assertOk();
    }

    public function test_revoking_a_token_that_does_not_exist_is_handled_quietly(): void
    {
        $user = $this->userWith(['properties.view']);

        Livewire::actingAs($user)->test(MyDevices::class)
            ->call('revoke', 999999)
            ->assertDispatched('notify', message: 'الرمز غير موجود');
    }

    public function test_revoke_all_clears_only_my_tokens(): void
    {
        $mine = $this->userWith(['properties.view']);
        $stranger = $this->userWith(['properties.view'], 'other@example.com');

        $mine->createToken('جوّالي', ['properties.view']);
        $mine->createToken('لوحيّي', ['properties.view']);
        $victim = $stranger->createToken('جوّال الغريب', ['properties.view']);

        Livewire::actingAs($mine)->test(MyDevices::class)
            ->call('revokeAll')
            ->assertDispatched('notify');

        $this->assertSame(0, $mine->tokens()->count());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $victim->accessToken->id]);
    }

    public function test_revoking_api_tokens_does_not_log_me_out_of_the_browser(): void
    {
        // جلسة المتصفح ليست رمزاً. لو كان الإبطال يطردك من الصفحة لصار
        // «إبطال كل الأجهزة» فعلاً لا يُستعمل أبداً.
        $user = $this->userWith(['properties.view']);
        $user->createToken('جوّال', ['properties.view']);

        $this->actingAs($user);

        Livewire::test(MyDevices::class)->call('revokeAll');

        $this->assertTrue(auth()->check());
        $this->get('/my-devices')->assertOk();
    }

    // ─── صدق الأعمدة ─────────────────────────────────

    public function test_last_used_at_is_really_updated_so_the_column_is_not_a_lie(): void
    {
        // عمود «آخر استعمال» هو ما يُقرّر به المستخدم أيّ جهاز يُبطل.
        // و Sanctum يُحدّثه بشرط config('sanctum.last_used_at') — وإيقافها
        // سطرٌ واحد يُحوّل العمود إلى «لم يُستعمل» دائماً، فيبدو كل جهاز
        // خامداً ويُبطل المستخدم الجهاز الخطأ.
        $user = $this->userWith(['properties.view']);
        $token = $user->createToken('جوّال', ['properties.view']);

        $this->assertNull($token->accessToken->fresh()->last_used_at);

        $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/me')->assertOk();

        $this->assertNotNull(
            $token->accessToken->fresh()->last_used_at,
            'last_used_at لا يُحدَّث — العمود في شاشة الأجهزة يعرض «لم يُستعمل» للجميع'
        );
    }

    // ─── الأثر ───────────────────────────────────────

    public function test_a_revocation_is_recorded_in_the_activity_log(): void
    {
        // الإصدار يُسجَّل، فالإبطال يُسجَّل: سجلٌّ يحمل نصف القصة أسوأ
        // من لا سجلّ، لأنه يُقرأ كأنه كامل.
        $user = $this->userWith(['properties.view']);
        $token = $user->createToken('جوّال أحمد', ['properties.view']);

        Livewire::actingAs($user)->test(MyDevices::class)
            ->call('revoke', $token->accessToken->id);

        $this->assertDatabaseHas('activity_log', [
            'log_name' => 'auth',
            'description' => 'إبطال رمز API',
            'causer_id' => $user->id,
        ]);
    }

    public function test_revoke_all_is_recorded_with_how_many_were_revoked(): void
    {
        $user = $this->userWith(['properties.view']);
        $user->createToken('جوّال', ['properties.view']);
        $user->createToken('لوحي', ['properties.view']);

        Livewire::actingAs($user)->test(MyDevices::class)->call('revokeAll');

        $activity = Activity::where('description', 'إبطال كل رموز API')->first();

        $this->assertNotNull($activity);
        $this->assertSame(2, $activity->properties['count']);
    }

    // ─── الوصول ──────────────────────────────────────

    public function test_a_guest_cannot_reach_the_page(): void
    {
        $this->get('/my-devices')->assertRedirect('/login');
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
            'email' => $email,
            'password' => 'secret-password',
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    }
}
