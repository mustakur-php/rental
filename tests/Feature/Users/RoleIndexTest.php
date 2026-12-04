<?php

namespace Tests\Feature\Users;

use App\Livewire\Users\RoleIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * شاشة الأدوار تكتب جدول الصلاحيات مباشرةً، وخطأ فيها يسحب الوصول من
 * الجميع أو يمنحه للجميع. أخطر ما فيها حالتان صامتتان: إمكان تجريد
 * super_admin من صلاحياته فيُقفل النظام بلا طريق رجوع، وإمكان تعديل
 * الأدوار لمن لا يملك roles.edit. الاختبارات أدناه تثبّت كلتيهما.
 */
class RoleIndexTest extends TestCase
{
    use RefreshDatabase;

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

    // ───────────────────── فتح المودال ─────────────────────

    public function test_opening_a_role_loads_its_current_permissions(): void
    {
        $this->loginAsSuperAdmin();

        $role = $this->aRole();
        $role->syncPermissions(['properties.view', 'properties.create']);

        $component = Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->assertSet('showModal', true)
            ->assertSet('editingRoleId', $role->id)
            ->assertSet('editingRoleName', 'accountant');

        $loaded = $component->get('selectedPermissions');
        sort($loaded);
        $this->assertSame(['properties.create', 'properties.view'], $loaded);
    }

    public function test_closing_the_modal_clears_the_editing_state(): void
    {
        $this->loginAsSuperAdmin();
        $role = $this->aRole();

        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->call('closeModal')
            ->assertSet('showModal', false)
            ->assertSet('editingRoleId', null)
            ->assertSet('editingRoleName', '')
            ->assertSet('selectedPermissions', []);
    }

    // ───────────────────── الحفظ ─────────────────────

    public function test_saving_replaces_the_roles_permissions_exactly(): void
    {
        $this->loginAsSuperAdmin();

        $role = $this->aRole();
        $role->syncPermissions(['properties.view', 'units.view']);

        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->set('selectedPermissions', ['contracts.view', 'contracts.create'])
            ->call('saveRole')
            ->assertSet('showModal', false);

        $after = $role->fresh()->permissions->pluck('name')->sort()->values()->all();

        $this->assertSame(
            ['contracts.create', 'contracts.view'],
            $after,
            'syncPermissions يجب أن يستبدل المجموعة كاملةً لا أن يضيف إليها'
        );
    }

    public function test_saving_an_empty_selection_strips_every_permission(): void
    {
        $this->loginAsSuperAdmin();

        $role = $this->aRole();
        $role->syncPermissions(['properties.view', 'units.view']);

        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->set('selectedPermissions', [])
            ->call('saveRole');

        $this->assertCount(0, $role->fresh()->permissions);
    }

    public function test_super_admin_always_keeps_every_permission(): void
    {
        $this->loginAsSuperAdmin();

        $superAdmin = Role::where('name', 'super_admin')->firstOrFail();
        $total      = Permission::count();
        $this->assertGreaterThan(0, $total);

        // محاولة تجريده: نُرسل صلاحية واحدة فقط
        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $superAdmin->id)
            ->set('selectedPermissions', ['properties.view'])
            ->call('saveRole');

        $this->assertCount(
            $total,
            $superAdmin->fresh()->permissions,
            'جُرّد super_admin من صلاحياته — هذا يقفل النظام بلا طريق رجوع'
        );
    }

    public function test_an_empty_selection_cannot_strip_super_admin_either(): void
    {
        $this->loginAsSuperAdmin();

        $superAdmin = Role::where('name', 'super_admin')->firstOrFail();
        $total      = Permission::count();

        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $superAdmin->id)
            ->set('selectedPermissions', [])
            ->call('saveRole');

        $this->assertCount($total, $superAdmin->fresh()->permissions);
    }

    // ───────────────────── تحديد مجال كامل ─────────────────────

    public function test_toggle_all_selects_then_clears_a_whole_domain(): void
    {
        $this->loginAsSuperAdmin();
        $role = $this->aRole();

        $propertyPermissions = Permission::where('name', 'like', 'properties.%')
            ->pluck('name')->sort()->values()->all();
        $this->assertNotEmpty($propertyPermissions);

        $component = Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->set('selectedPermissions', [])
            ->call('toggleAll', 'properties');

        $selected = $component->get('selectedPermissions');
        sort($selected);
        $this->assertSame($propertyPermissions, $selected, 'لم يُحدَّد المجال كاملاً');

        // نقرة ثانية تُفرّغه
        $component->call('toggleAll', 'properties');
        $this->assertSame([], $component->get('selectedPermissions'));
    }

    public function test_toggle_all_leaves_other_domains_untouched(): void
    {
        $this->loginAsSuperAdmin();
        $role = $this->aRole();

        $component = Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->set('selectedPermissions', ['contracts.view'])
            ->call('toggleAll', 'properties');

        $this->assertContains(
            'contracts.view',
            $component->get('selectedPermissions'),
            'تحديد مجال أزال اختياراً من مجال آخر'
        );

        // وإلغاؤه لا يمسّها كذلك
        $component->call('toggleAll', 'properties');
        $this->assertSame(['contracts.view'], $component->get('selectedPermissions'));
    }

    public function test_toggle_all_does_not_duplicate_already_selected_permissions(): void
    {
        $this->loginAsSuperAdmin();
        $role = $this->aRole();

        $component = Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->set('selectedPermissions', ['properties.view'])
            ->call('toggleAll', 'properties');

        $selected = $component->get('selectedPermissions');
        $this->assertSame(
            count($selected),
            count(array_unique($selected)),
            'تكرّرت صلاحية في المصفوفة'
        );
    }

    // ───────────────────── الصلاحيات ─────────────────────

    public function test_saving_requires_the_roles_edit_permission(): void
    {
        $this->loginWithPermissions(['roles.view']);

        $role = $this->aRole();
        $role->syncPermissions(['properties.view']);

        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $role->id)
            ->set('selectedPermissions', ['properties.view', 'properties.create', 'users.create'])
            ->call('saveRole')
            ->assertDispatched('notify');

        $this->assertSame(
            ['properties.view'],
            $role->fresh()->permissions->pluck('name')->all(),
            'عُدّلت صلاحيات دور بلا صلاحية roles.edit — تصعيد امتياز'
        );
    }

    public function test_a_role_without_roles_edit_cannot_grant_itself_more(): void
    {
        // الحالة الأخطر: دور يمنح نفسه صلاحيات لا يملكها
        $user    = $this->loginWithPermissions(['roles.view']);
        $limited = Role::where('name', 'limited')->firstOrFail();

        Livewire::test(RoleIndex::class)
            ->call('openEditModal', $limited->id)
            ->set('selectedPermissions', Permission::pluck('name')->all())
            ->call('saveRole');

        $this->assertSame(
            ['roles.view'],
            $limited->fresh()->permissions->pluck('name')->all()
        );
        $this->assertFalse($user->fresh()->can('users.create'));
    }

    // ───────────────────── التجميع والعرض ─────────────────────

    public function test_permissions_are_grouped_by_domain_with_arabic_labels(): void
    {
        $this->loginAsSuperAdmin();

        $grouped = Livewire::test(RoleIndex::class)->instance()->getGroupedPermissions();

        $this->assertArrayHasKey('properties', $grouped);
        $this->assertSame('العقارات', $grouped['properties']['label']);

        $names = array_column($grouped['properties']['permissions'], 'name');
        $this->assertContains('properties.view', $names);
        $this->assertNotContains('units.view', $names, 'صلاحية من مجال آخر تسرّبت للمجموعة');

        // كل صلاحية موجودة تظهر في مجموعة واحدة بالضبط
        $flat = [];
        foreach ($grouped as $domain) {
            $flat = array_merge($flat, array_column($domain['permissions'], 'name'));
        }
        $this->assertCount(Permission::count(), $flat);
        $this->assertSame(count($flat), count(array_unique($flat)));
    }

    public function test_every_permission_is_labelled_in_arabic(): void
    {
        // الواجهة عربية بالكامل، والمسمّيات مكتوبة يدوياً — فكل صلاحية
        // تُضاف بلا مسمّى تظهر باسمها الإنجليزي في شاشة الأدوار بلا أن
        // يسقط اختبار. مرّت من هذه الفجوة tenants.anonymize و
        // tenants.data_subject ومجالا notifications و archive.
        $this->loginAsSuperAdmin();

        $grouped = Livewire::test(RoleIndex::class)->instance()->getGroupedPermissions();

        $hasLatin = fn (string $text) => preg_match('/[A-Za-z]/', $text) === 1;

        foreach ($grouped as $domain => $group) {
            $this->assertFalse(
                $hasLatin($group['label']),
                "مجال «{$domain}» بلا مسمّى عربي في RoleIndex"
            );

            foreach ($group['permissions'] as $permission) {
                $this->assertFalse(
                    $hasLatin($permission['action']),
                    "الصلاحية «{$permission['name']}» بلا مسمّى عربي لفعلها"
                );
            }
        }
    }

    public function test_the_list_shows_each_role_with_its_counts(): void
    {
        $this->loginAsSuperAdmin();

        $role = $this->aRole();
        $role->syncPermissions(['properties.view', 'units.view']);
        User::factory()->create(['status' => 'active'])->assignRole($role);

        $roles = Livewire::test(RoleIndex::class)->viewData('roles');

        $accountant = $roles->firstWhere('name', 'accountant');
        $this->assertNotNull($accountant);
        $this->assertSame(2, $accountant->permissions_count);
        $this->assertSame(1, $accountant->users_count);
    }
}
