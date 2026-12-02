<?php

namespace Tests\Feature\Security;

use App\Domains\Company\Models\Company;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Livewire\Properties\LeaseContractUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * حماية المسار (permission:properties.view) تحرس فتح الصفحة لا استدعاء إجراءات
 * Livewire عليها. هذه الاختبارات تثبّت أن صلاحية العرض وحدها لا تكفي للكتابة.
 */
class LeaseContractUploadAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_view_only_user_cannot_delete_the_contract_file(): void
    {
        Storage::fake('public');
        $lease = $this->makeLeaseWithFile();
        $this->loginWith(['properties.view']);

        Livewire::test(LeaseContractUpload::class, [
            'leaseId'     => $lease->id,
            'currentPath' => $lease->contract_file_path,
        ])->call('deleteFile');

        $this->assertNotNull($lease->fresh()->contract_file_path, 'حُذف مسار الملف بصلاحية عرض فقط');
        Storage::disk('public')->assertExists($lease->contract_file_path);
    }

    public function test_a_view_only_user_cannot_replace_the_contract_file(): void
    {
        Storage::fake('public');
        $lease = $this->makeLeaseWithFile();
        $original = $lease->contract_file_path;
        $this->loginWith(['properties.view']);

        Livewire::test(LeaseContractUpload::class, [
            'leaseId'     => $lease->id,
            'currentPath' => $original,
        ])
            ->set('file', UploadedFile::fake()->create('replacement.pdf', 50, 'application/pdf'))
            ->call('save');

        $this->assertSame($original, $lease->fresh()->contract_file_path, 'استُبدل الملف بصلاحية عرض فقط');
    }

    public function test_an_editor_can_delete_the_contract_file(): void
    {
        Storage::fake('public');
        $lease = $this->makeLeaseWithFile();
        $this->loginWith(['properties.view', 'properties.edit']);

        Livewire::test(LeaseContractUpload::class, [
            'leaseId'     => $lease->id,
            'currentPath' => $lease->contract_file_path,
        ])->call('deleteFile');

        $this->assertNull($lease->fresh()->contract_file_path, 'مُنع صاحب صلاحية التعديل من الحذف');
    }

    private function loginWith(array $permissions): User
    {
        foreach ($permissions as $p) {
            Permission::firstOrCreate(['name' => $p, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => 'limited-'.md5(implode(',', $permissions)), 'guard_name' => 'web']);
        $role->syncPermissions($permissions);

        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    private function makeLeaseWithFile(): PropertyLease
    {
        $company = Company::create(['code' => 'C-AUTH', 'name' => 'Auth Co', 'status' => 'active']);

        $property = Property::create([
            'company_id'     => $company->id,
            'code'           => 'P-AUTH',
            'name'           => 'Auth Property',
            'type'           => 'residential',
            'ownership_type' => 'leased',
            'status'         => 'active',
        ]);

        $path = UploadedFile::fake()->create('contract.pdf', 50, 'application/pdf')
            ->store('owner-contracts', 'public');

        return PropertyLease::create([
            'property_id'        => $property->id,
            'owner_name'         => 'Owner',
            'contract_file_path' => $path,
            'start_date'         => now()->subMonth()->toDateString(),
            'end_date'           => now()->addYear()->toDateString(),
            'total_amount'       => 60000,
            'vat_rate'           => 0,
            'vat_amount'         => 0,
            'total_with_vat'     => 60000,
            'payment_cycle'      => 'annually',
            'installments_count' => 1,
            'status'             => 'active',
        ]);
    }
}
