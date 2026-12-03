<?php

namespace Tests\Feature\Users;

use App\Livewire\Users\UserIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * إدارة المستخدمين هي الشاشة التي تُمنح منها الصلاحيات، فأي خلل فيها
 * خلل في التحكم بالوصول نفسه — ولم يكن عليها اختبار واحد. ما يلي يثبّت
 * الضمانات التي تُسكِت الكسر بلا خطأ: عدم محو كلمة المرور عند تعديل
 * لا يمسّها، ومنع المستخدم من تعطيل أو حذف نفسه، ورفض كل فعل لمن لا
 * يملك صلاحيته.
 */
class UserIndexTest extends TestCase
{
    use RefreshDatabase;

    /** يُسجّل الدخول بدور يملك الصلاحيات المعطاة فقط */
    private function loginWithPermissions(array $permissions): User
    {
        $this->ensurePermissionsExist();

        $role = Role::firstOrCreate(
            ['name' => 'limited', 'guard_name' => 'web'],
            ['description' => 'دور محدود']
        );
        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function aRole(string $name = 'accountant'): Role
    {
        return Role::firstOrCreate(
            ['name' => $name, 'guard_name' => 'web'],
            ['description' => 'محاسب']
        );
    }

    // ───────────────────────── الإنشاء ─────────────────────────

    public function test_a_user_is_created_with_a_hashed_password_and_a_role(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole();

        Livewire::test(UserIndex::class)
            ->call('openCreateModal')
            ->set('name', 'محمد الموظف')
            ->set('email', 'staff@example.test')
            ->set('phone', '0500000000')
            ->set('password', 'Secret#2026')
            ->set('passwordConfirm', 'Secret#2026')
            ->set('role', 'accountant')
            ->set('status', 'active')
            ->call('createUser')
            ->assertHasNoErrors()
            ->assertSet('showModal', false);

        $created = User::where('email', 'staff@example.test')->firstOrFail();

        $this->assertSame('محمد الموظف', $created->name);
        $this->assertSame('active', $created->status);
        $this->assertTrue($created->hasRole('accountant'));

        // كلمة المرور مُعمّاة ولا تُخزَّن كنص صريح
        $this->assertNotSame('Secret#2026', $created->password);
        $this->assertTrue(Hash::check('Secret#2026', $created->password));
    }

    public function test_a_duplicate_email_is_rejected(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole();
        User::factory()->create(['email' => 'taken@example.test', 'status' => 'active']);

        Livewire::test(UserIndex::class)
            ->call('openCreateModal')
            ->set('name', 'مكرر')
            ->set('email', 'taken@example.test')
            ->set('password', 'Secret#2026')
            ->set('passwordConfirm', 'Secret#2026')
            ->set('role', 'accountant')
            ->call('createUser')
            ->assertHasErrors(['email' => 'unique']);

        $this->assertSame(1, User::where('email', 'taken@example.test')->count());
    }

    public function test_a_mismatched_password_confirmation_is_rejected(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole();

        Livewire::test(UserIndex::class)
            ->call('openCreateModal')
            ->set('name', 'غير متطابق')
            ->set('email', 'mismatch@example.test')
            ->set('password', 'Secret#2026')
            ->set('passwordConfirm', 'Different#2026')
            ->set('role', 'accountant')
            ->call('createUser')
            ->assertHasErrors(['passwordConfirm' => 'same']);

        $this->assertNull(User::where('email', 'mismatch@example.test')->first());
    }

    public function test_a_role_that_does_not_exist_is_rejected(): void
    {
        $this->loginAsSuperAdmin();

        Livewire::test(UserIndex::class)
            ->call('openCreateModal')
            ->set('name', 'دور وهمي')
            ->set('email', 'ghost@example.test')
            ->set('password', 'Secret#2026')
            ->set('passwordConfirm', 'Secret#2026')
            ->set('role', 'no_such_role')
            ->call('createUser')
            ->assertHasErrors(['role' => 'exists']);
    }

    // ───────────────────────── التعديل ─────────────────────────

    public function test_editing_without_touching_the_password_keeps_the_old_hash(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole();

        $target = User::factory()->create([
            'email'    => 'keep@example.test',
            'password' => Hash::make('Original#2026'),
            'status'   => 'active',
        ]);
        $target->assignRole('accountant');
        $hashBefore = $target->password;

        Livewire::test(UserIndex::class)
            ->call('openEditModal', $target->id)
            ->set('name', 'اسم جديد')
            ->call('updateUser')
            ->assertHasNoErrors();

        $target->refresh();
        $this->assertSame('اسم جديد', $target->name);
        $this->assertSame(
            $hashBefore,
            $target->password,
            'تعديل لا يمسّ كلمة المرور يجب ألا يغيّر التعمية'
        );
        $this->assertTrue(Hash::check('Original#2026', $target->password));
    }

    public function test_editing_with_a_new_password_replaces_the_hash(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole();

        $target = User::factory()->create([
            'password' => Hash::make('Original#2026'),
            'status'   => 'active',
        ]);
        $target->assignRole('accountant');

        Livewire::test(UserIndex::class)
            ->call('openEditModal', $target->id)
            ->set('password', 'Rotated#2026')
            ->set('passwordConfirm', 'Rotated#2026')
            ->call('updateUser')
            ->assertHasNoErrors();

        $target->refresh();
        $this->assertTrue(Hash::check('Rotated#2026', $target->password));
        $this->assertFalse(Hash::check('Original#2026', $target->password));
    }

    public function test_a_user_can_keep_their_own_email_when_edited(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole();

        $target = User::factory()->create(['email' => 'self@example.test', 'status' => 'active']);
        $target->assignRole('accountant');

        // قاعدة unique يجب أن تستثني الصف المُعدَّل، وإلا استحال تعديل الاسم وحده
        Livewire::test(UserIndex::class)
            ->call('openEditModal', $target->id)
            ->set('name', 'نفس البريد')
            ->call('updateUser')
            ->assertHasNoErrors();

        $this->assertSame('self@example.test', $target->fresh()->email);
    }

    public function test_changing_the_role_replaces_the_previous_one(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole('accountant');
        $this->aRole('viewer');

        $target = User::factory()->create(['status' => 'active']);
        $target->assignRole('accountant');

        Livewire::test(UserIndex::class)
            ->call('openEditModal', $target->id)
            ->set('role', 'viewer')
            ->call('updateUser')
            ->assertHasNoErrors();

        $target->refresh()->load('roles');
        $this->assertTrue($target->hasRole('viewer'));
        $this->assertFalse($target->hasRole('accountant'), 'syncRoles يجب أن يستبدل لا أن يضيف');
    }

    // ──────────────── حماية الحساب الحالي ────────────────

    public function test_a_user_cannot_delete_their_own_account(): void
    {
        $me = $this->loginAsSuperAdmin();

        // ① المودال لا يُفتح أصلاً
        Livewire::test(UserIndex::class)
            ->call('confirmDelete', $me->id)
            ->assertSet('showDeleteConfirm', false)
            ->assertSet('deletingId', null);

        // ② وحتى لو فُرض المعرّف على الحالة، الحذف يُرفض
        Livewire::test(UserIndex::class)
            ->set('deletingId', $me->id)
            ->call('deleteUser');

        $this->assertNotNull(User::find($me->id), 'حُذف الحساب الحالي');
    }

    public function test_a_user_cannot_deactivate_their_own_account(): void
    {
        $me = $this->loginAsSuperAdmin();

        Livewire::test(UserIndex::class)->call('toggleStatus', $me->id);

        $this->assertSame('active', $me->fresh()->status, 'عُطّل الحساب الحالي');
    }

    public function test_another_user_can_be_deleted_and_deactivated(): void
    {
        $this->loginAsSuperAdmin();
        $target = User::factory()->create(['status' => 'active']);

        Livewire::test(UserIndex::class)->call('toggleStatus', $target->id);
        $this->assertSame('inactive', $target->fresh()->status);

        Livewire::test(UserIndex::class)->call('toggleStatus', $target->id);
        $this->assertSame('active', $target->fresh()->status);

        Livewire::test(UserIndex::class)
            ->call('confirmDelete', $target->id)
            ->assertSet('showDeleteConfirm', true)
            ->call('deleteUser')
            ->assertSet('showDeleteConfirm', false);

        $this->assertNull(User::find($target->id));
    }

    // ───────────────────────── الصلاحيات ─────────────────────────

    public function test_creating_a_user_requires_the_create_permission(): void
    {
        $this->loginWithPermissions(['users.view']);
        $this->aRole();

        Livewire::test(UserIndex::class)
            ->call('openCreateModal')
            ->set('name', 'بلا صلاحية')
            ->set('email', 'denied@example.test')
            ->set('password', 'Secret#2026')
            ->set('passwordConfirm', 'Secret#2026')
            ->set('role', 'accountant')
            ->call('createUser')
            ->assertDispatched('notify');

        $this->assertNull(
            User::where('email', 'denied@example.test')->first(),
            'أُنشئ مستخدم بلا صلاحية users.create'
        );
    }

    public function test_editing_a_user_requires_the_edit_permission(): void
    {
        $this->loginWithPermissions(['users.view']);
        $this->aRole();
        $target = User::factory()->create(['name' => 'الاسم الأصلي', 'status' => 'active']);
        $target->assignRole('accountant');

        Livewire::test(UserIndex::class)
            ->call('openEditModal', $target->id)
            ->set('name', 'اسم مسروق')
            ->call('updateUser');

        $this->assertSame('الاسم الأصلي', $target->fresh()->name);
    }

    public function test_deactivating_and_deleting_require_the_deactivate_permission(): void
    {
        $this->loginWithPermissions(['users.view']);
        $target = User::factory()->create(['status' => 'active']);

        Livewire::test(UserIndex::class)->call('toggleStatus', $target->id);
        $this->assertSame('active', $target->fresh()->status);

        Livewire::test(UserIndex::class)
            ->call('confirmDelete', $target->id)
            ->call('deleteUser');
        $this->assertNotNull(User::find($target->id));
    }

    // ───────────────────────── الفلاتر ─────────────────────────

    public function test_the_list_can_be_filtered_by_search_role_and_status(): void
    {
        $this->loginAsSuperAdmin();
        $this->aRole('accountant');
        $this->aRole('viewer');

        $accountant = User::factory()->create(['name' => 'سعد المحاسب', 'email' => 'saad@example.test', 'status' => 'active']);
        $accountant->assignRole('accountant');

        $viewer = User::factory()->create(['name' => 'نورة المشاهدة', 'email' => 'noura@example.test', 'status' => 'inactive']);
        $viewer->assignRole('viewer');

        // بالبحث في الاسم
        Livewire::test(UserIndex::class)
            ->set('search', 'سعد')
            ->assertSee('سعد المحاسب')
            ->assertDontSee('نورة المشاهدة');

        // بالبحث في البريد
        Livewire::test(UserIndex::class)
            ->set('search', 'noura@')
            ->assertSee('نورة المشاهدة')
            ->assertDontSee('سعد المحاسب');

        // بالدور
        Livewire::test(UserIndex::class)
            ->set('roleFilter', 'viewer')
            ->assertSee('نورة المشاهدة')
            ->assertDontSee('سعد المحاسب');

        // بالحالة
        Livewire::test(UserIndex::class)
            ->set('statusFilter', 'inactive')
            ->assertSee('نورة المشاهدة')
            ->assertDontSee('سعد المحاسب');
    }

    public function test_changing_a_filter_resets_pagination(): void
    {
        $this->loginAsSuperAdmin();
        User::factory()->count(20)->create(['status' => 'active']);

        Livewire::test(UserIndex::class)
            ->set('paginators.page', 2)
            ->set('search', 'لا يوجد')
            ->assertSet('paginators.page', 1);
    }

    public function test_the_permissions_the_screen_grants_all_exist(): void
    {
        // الشاشة تحرس أفعالها بهذه الأسماء؛ خطأ مطبعي في أحدها يفتح الفعل
        // لمن لا يملكه أو يغلقه على الجميع، بلا أي خطأ ظاهر.
        $this->ensurePermissionsExist();

        foreach (['users.create', 'users.edit', 'users.deactivate'] as $permission) {
            $this->assertNotNull(
                Permission::where('name', $permission)->where('guard_name', 'web')->first(),
                "الصلاحية {$permission} غير معرّفة"
            );
        }
    }
}
