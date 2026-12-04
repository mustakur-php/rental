<?php

namespace Tests\Feature\Compliance;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Contract\Models\Contract;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Tenant\Services\DataRetentionService;
use App\Domains\Unit\Models\Unit;
use App\Livewire\Archive\ArchiveIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * سياسة الاحتفاظ بالبيانات الشخصية ومحوها (CMP-01).
 *
 * كان النظام يحفظ الهوية وتاريخ الميلاد والجوال والبريد والعنوان بلا
 * أي سقف زمني، والأرشفة فيه إخفاءٌ لا حذف. قرار المستخدم: خمس سنوات
 * من انتهاء آخر عقد، ومحوٌ يدوي بعد مراجعة.
 *
 * ومعيار الصواب هنا ليس «مُحيت الحقول» بل أيضاً: أن لا يُمحى من ليس
 * مستحقّاً، وأن السجل المالي يبقى كاملاً بعد المحو — فهو الغرض الذي
 * من أجله لم نحذف المستأجر.
 */
class DataRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ─── الاستحقاق ───────────────────────────────────

    public function test_a_tenant_whose_last_contract_ended_long_ago_is_eligible(): void
    {
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');

        $this->assertTrue(app(DataRetentionService::class)->isEligible($tenant));
    }

    public function test_a_tenant_whose_contract_ended_inside_the_period_is_not_eligible(): void
    {
        // انتهى قبل ثلاث سنوات: داخل الخمس، فلا يُمحى
        $tenant = $this->tenantWithEndedContract('2023-01-01', '2023-12-31');

        $this->assertFalse(app(DataRetentionService::class)->isEligible($tenant));
    }

    public function test_a_tenant_with_an_active_contract_is_never_eligible(): void
    {
        // عقدٌ قديم انتهى، وعقدٌ نشط: المدة انقضت على الأول لكن
        // العلاقة قائمة. محوُ بياناته كان سيُفقد هوية مستأجرٍ حالي.
        $tenant = $this->tenantWithEndedContract('2017-01-01', '2017-12-31');
        $this->addActiveContract($tenant);

        $this->assertFalse(
            app(DataRetentionService::class)->isEligible($tenant),
            'استُحقّ للمحو مستأجرٌ له عقد نشط'
        );
    }

    public function test_the_termination_date_wins_over_the_end_date(): void
    {
        // عقدٌ مدَّته حتى 2028 لكنه أُنهي في 2019: النهاية الفعلية هي
        // الإنهاء. القياس بـ end_date وحده كان سيُبقي بياناته تسع
        // سنوات زائدة.
        $tenant   = $this->tenantWithEndedContract('2018-01-01', '2028-12-31');
        $contract = $tenant->contracts()->firstOrFail();
        $contract->update(['termination_date' => '2019-06-30', 'status' => 'early_ended']);

        $this->assertTrue(app(DataRetentionService::class)->isEligible($tenant));
    }

    public function test_a_tenant_with_no_contract_at_all_is_measured_from_creation(): void
    {
        $old = Tenant::create(['code' => 'T-OLD', 'type' => 'individual', 'name' => 'قديم', 'status' => 'active']);
        DB::table('tenants')->where('id', $old->id)->update(['created_at' => '2018-01-01']);

        $fresh = Tenant::create(['code' => 'T-NEW', 'type' => 'individual', 'name' => 'جديد', 'status' => 'active']);

        $service = app(DataRetentionService::class);

        $this->assertTrue($service->isEligible($old->fresh()));
        $this->assertFalse($service->isEligible($fresh));
    }

    public function test_an_already_erased_tenant_leaves_the_list(): void
    {
        // بلا علامة anonymized_at يبقى من مُحي في القائمة إلى الأبد،
        // لأن حقوله الفارغة لا تُميّزه عمّن لم تُدخَل بياناته أصلاً.
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        $service = app(DataRetentionService::class);

        $service->anonymize($tenant);

        $this->assertFalse($service->isEligible($tenant->fresh()));
        $this->assertSame(0, $service->eligible()->count());
    }

    // ─── المحو نفسه ──────────────────────────────────

    public function test_erasing_clears_the_identifiers_and_keeps_the_financial_record(): void
    {
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        $tenant->update([
            'national_id' => '1098765432',
            'birth_date'  => '1990-05-05',
            'mobile'      => '0501234567',
            'email'       => 'a@example.com',
            'address'     => 'الرياض',
        ]);

        $contractId   = $tenant->contracts()->value('id');
        $scheduleCount = Contract::find($contractId)->paymentSchedules()->count();

        app(DataRetentionService::class)->anonymize($tenant);

        $fresh = $tenant->fresh();

        $this->assertNull($fresh->national_id);
        $this->assertNull($fresh->birth_date);
        $this->assertNull($fresh->mobile);
        $this->assertNull($fresh->email);
        $this->assertNull($fresh->address);
        $this->assertNotNull($fresh->anonymized_at);

        // البصمة تُمحى مع الهوية: من يملك القاعدة ويُخمّن رقماً
        // يستطيع تأكيد المطابقة ببصمته، فإبقاؤها يُبطل المحو.
        $this->assertNull(DB::table('tenants')->where('id', $tenant->id)->value('national_id_hash'));

        // وهذا هو الغرض: السجل المالي باقٍ كاملاً
        $this->assertNotNull(Contract::find($contractId));
        $this->assertSame($scheduleCount, Contract::find($contractId)->paymentSchedules()->count());
        $this->assertSame($tenant->id, Contract::find($contractId)->tenant_id);
    }

    public function test_the_name_is_deliberately_kept(): void
    {
        // المتفق عليه خمسة حقول، والاسم ليس أحدها. يُثبَّت هنا كي
        // يكون القرار مرئياً في الاختبارات لا مستوراً في الكود.
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');

        app(DataRetentionService::class)->anonymize($tenant);

        $this->assertSame('مستأجر', $tenant->fresh()->name);
    }

    public function test_erasing_a_tenant_that_is_not_eligible_is_refused(): void
    {
        $tenant = $this->tenantWithEndedContract('2023-01-01', '2023-12-31');
        $tenant->update(['national_id' => '1098765432']);

        $this->expectException(ValidationException::class);

        try {
            app(DataRetentionService::class)->anonymize($tenant);
        } finally {
            $this->assertSame('1098765432', $tenant->fresh()->national_id, 'مُحيت بيانات غير مستحقّة');
        }
    }

    public function test_the_erasure_is_recorded_as_its_own_event(): void
    {
        // محوٌ لا يُسترجع يجب أن يُثبت أنه جرى ومتى، وأن يُميَّز عن
        // تعديلٍ عادي مسح الحقول باليد.
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        $tenant->update(['mobile' => '0501234567']);
        DB::table('activity_log')->delete();

        app(DataRetentionService::class)->anonymize($tenant);

        $entry = DB::table('activity_log')
            ->where('subject_type', Tenant::class)
            ->where('subject_id', $tenant->id)
            ->where('event', 'anonymized')
            ->first();

        $this->assertNotNull($entry, 'لم يُسجَّل المحو كحدث مستقلّ');
        $this->assertStringContainsString('mobile', $entry->properties);
    }

    public function test_the_erasure_is_logged_even_when_nothing_was_stored(): void
    {
        // لا حقل مسجَّل يتغيّر عند من لا معرّفات له، و anonymized_at
        // ليس في fillable — فالسجل التلقائي وحده كان يترك الفعل بلا أثر.
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        DB::table('activity_log')->delete();

        app(DataRetentionService::class)->anonymize($tenant);

        $this->assertSame(
            1,
            DB::table('activity_log')->where('event', 'anonymized')->count(),
            'مُحي مستأجرٌ بلا أي أثر في سجل الحركات'
        );
    }

    public function test_the_erasure_writes_no_erased_value_into_any_log_entry(): void
    {
        // الفحص على السجل كله لا على القيد الصريح وحده: السجل التلقائي
        // كان يكتب قيد "updated" بـ old.mobile و old.email و old.address
        // في الكتابة نفسها، فكان المحو يُثبّت ما محاه في جدولٍ يُعرض في
        // شاشة سجل الحركات. فحصُ قيدٍ واحد كان سيمرّ على ذلك.
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        $tenant->update([
            'national_id' => '1098765432',
            'mobile'      => '0501234567',
            'email'       => 'leak@example.com',
            'address'     => 'حيّ النرجس',
        ]);
        DB::table('activity_log')->delete();

        app(DataRetentionService::class)->anonymize($tenant);

        // الخاصيّات تُخزَّن JSON بهروب \uXXXX، فالبحث عن نصٍّ عربي فيها
        // لا يُطابق أبداً ويمرّ الاختبار كاذباً. يُفكّ ويُعاد ترميزه.
        $rows = DB::table('activity_log')->pluck('properties');
        $this->assertNotEmpty($rows, 'لا قيد في السجل — الفحص بلا معنى');

        $log = $rows
            ->map(fn ($p) => json_encode(json_decode((string) $p, true), JSON_UNESCAPED_UNICODE))
            ->implode("\n");

        foreach (['1098765432', '0501234567', 'leak@example.com', 'حيّ النرجس'] as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $log,
                "المحو كتب «{$secret}» في سجل الحركات"
            );
        }
    }

    // ─── عبر الشاشة ──────────────────────────────────

    public function test_the_retention_tab_lists_only_eligible_tenants(): void
    {
        $this->loginAsSuperAdmin();
        $due    = $this->tenantWithEndedContract('2019-01-01', '2019-12-31', 'مستحقّ', 'T-DUE');
        $notDue = $this->tenantWithEndedContract('2023-01-01', '2023-12-31', 'غير مستحقّ', 'T-NOT');

        Livewire::test(ArchiveIndex::class)
            ->call('setTab', 'retention')
            ->assertSee('T-DUE')
            ->assertDontSee('T-NOT');
    }

    public function test_the_screen_erases_after_a_confirmation_step(): void
    {
        $this->loginAsSuperAdmin();
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        $tenant->update(['national_id' => '1098765432']);

        Livewire::test(ArchiveIndex::class)
            ->call('setTab', 'retention')
            ->call('confirmAnonymize', $tenant->id)
            ->assertSet('anonymizingTenantId', $tenant->id)
            ->call('anonymizeTenant')
            ->assertDispatched('notify')
            ->assertSet('anonymizingTenantId', null);

        $this->assertNull($tenant->fresh()->national_id);
    }

    public function test_erasing_requires_its_own_permission_not_the_archive_one(): void
    {
        // الأرشفة إخفاءٌ يُراجَع والمحو لا يُسترجع، فلا يصحّ أن
        // يفتحهما مفتاح واحد. tenants.archive وحدها لا تكفي.
        $tenant = $this->tenantWithEndedContract('2019-01-01', '2019-12-31');
        $tenant->update(['national_id' => '1098765432']);

        $this->ensurePermissionsExist();
        $role = \Spatie\Permission\Models\Role::firstOrCreate(
            ['name' => 'archiver', 'guard_name' => 'web'],
            ['description' => 'أرشفة فقط']
        );
        $role->syncPermissions(['archive.view', 'tenants.view', 'tenants.archive']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $user = \App\Models\User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $this->actingAs($user);

        Livewire::test(ArchiveIndex::class)
            ->set('anonymizingTenantId', $tenant->id)
            ->call('anonymizeTenant');

        $this->assertSame(
            '1098765432',
            $tenant->fresh()->national_id,
            'مُحيت معرّفات بصلاحية tenants.archive وحدها'
        );
    }

    // ─── التهيئة ─────────────────────────────────────

    private function tenantWithEndedContract(
        string $start,
        string $end,
        string $name = 'مستأجر',
        string $code = 'T-RT'
    ): Tenant {
        $company  = Company::create(['code' => 'C-'.$code, 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-'.$code, 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-'.$code, 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);
        $tenant = Tenant::create([
            'code' => $code, 'type' => 'individual', 'name' => $name, 'status' => 'active',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    $start,
            endDate:      $end,
            billingCycle: 'annually',
            totalAmount:  12000,
            vatRate:      0,
        ));

        $contract->update(['status' => 'ended']);

        return $tenant->fresh();
    }

    private function addActiveContract(Tenant $tenant): Contract
    {
        $property = Property::query()->firstOrFail();
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-ACT', 'name' => 'وحدة نشطة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);

        return app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    '2026-01-01',
            endDate:      '2027-12-31',
            billingCycle: 'annually',
            totalAmount:  24000,
            vatRate:      0,
        ));
    }
}
