<?php

namespace Tests;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\Models\Permission;

abstract class TestCase extends BaseTestCase
{
    /**
     * Create (or find) a super_admin user and log in as them.
     * This user has all permissions, so permission checks pass in tests.
     */
    protected function loginAsSuperAdmin(): User
    {
        // Ensure all permissions exist (needed for fresh DB in tests)
        $this->ensurePermissionsExist();

        $role = Role::firstOrCreate(
            ['name' => 'super_admin', 'guard_name' => 'web'],
            ['description' => 'مدير النظام']
        );

        $role->syncPermissions(Permission::all());

        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);

        $this->actingAs($user);

        return $user;
    }

    /**
     * تُنشئ كل صلاحيات النظام في قاعدة بيانات الاختبار.
     *
     * القائمة تأتي من الـ seeder لا من نسخة هنا. كانت نسخةً يدوية
     * تباعدت عنه فعلاً: نقصتها payments.edit و maintenance.delete.
     * وأثر ذلك ليس اختباراً ناقصاً بل اختباراً كاذباً — loginAsSuperAdmin
     * يمنح Permission::all()، فصلاحية غائبة هنا لا يملكها أحد في
     * الاختبارات، فيبدو حارسٌ صحيح كأنه يكسر النظام.
     */
    protected function ensurePermissionsExist(): void
    {
        foreach (RolePermissionSeeder::allPermissions() as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }
}
