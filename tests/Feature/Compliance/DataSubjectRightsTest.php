<?php

namespace Tests\Feature\Compliance;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Tenant\Services\DataRetentionService;
use App\Domains\Tenant\Services\DataSubjectService;
use App\Domains\Unit\Models\Unit;
use App\Livewire\Tenants\TenantDataSubject;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * حقوق صاحب البيانات: الوصول · التصحيح · المحو (CMP-03).
 *
 * ومعيار الصواب هنا ليس «الشاشة تعمل» بل: أن النسخة لا تُغفل موضعاً
 * يحفظ بيانات، وأن الرفض يُسجَّل لا يُنسى، وأن ما مُحي من جدوله لا
 * يعود من جدول التدقيق.
 */
class DataSubjectRightsTest extends TestCase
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

    // ─── الوصول ──────────────────────────────────────

    public function test_the_report_holds_every_personal_field_that_is_stored(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update([
            'national_id' => '1098765432',
            'mobile'      => '0501234567',
            'email'       => 'a@example.com',
            'address'     => 'الرياض',
            'nationality' => 'سعودي',
        ]);

        $personal = app(DataSubjectService::class)->personalData($tenant->fresh());

        $this->assertSame('1098765432', $personal['رقم الهوية']);
        $this->assertSame('0501234567', $personal['الجوال']);
        $this->assertSame('الرياض', $personal['العنوان']);
        // الجنسية خارج نطاق المحو لكنها داخل نطاق الوصول: الحقّ في
        // معرفة ما يُحفظ أوسع من الحقّ في محوه.
        $this->assertSame('سعودي', $personal['الجنسية']);
    }

    public function test_empty_fields_are_left_out_of_the_report(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);

        $personal = app(DataSubjectService::class)->personalData($tenant);

        $this->assertArrayNotHasKey('الجوال', $personal);
        $this->assertArrayHasKey('الاسم', $personal);
    }

    public function test_the_report_covers_the_contracts_and_the_payments(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);

        $report = app(DataSubjectService::class)->report($tenant);

        $this->assertCount(1, $report['contracts']);
        $this->assertSame(0, $report['payments']->count());
        $this->assertSame(5, $report['retention']['years']);
        $this->assertSame('2024-12-31', $report['retention']['eligible_from']);
    }

    public function test_the_eligibility_date_is_null_while_a_contract_is_active(): void
    {
        // لا تاريخ استحقاق لمن العلاقة معه قائمة — وعرضُ تاريخٍ هنا
        // كان سيوحي بأن المحو مؤجَّل لا ممتنع.
        $tenant = $this->tenant(['2026-01-01', '2027-12-31'], active: true);

        $this->assertNull(app(DataRetentionService::class)->eligibleFrom($tenant));
    }

    public function test_the_change_history_names_the_fields_without_their_values(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501234567']);

        $changes = app(DataSubjectService::class)->changeHistory($tenant->fresh());

        $this->assertNotEmpty($changes);
        $this->assertContains('الجوال', $changes->first()['changed']);
        $this->assertStringNotContainsString('0501234567', json_encode($changes->toArray()));
    }

    // ─── المحو بطلب ──────────────────────────────────

    public function test_an_erasure_request_inside_the_period_is_refused_and_recorded(): void
    {
        $tenant = $this->tenant(['2023-01-01', '2023-12-31']);
        $tenant->update(['mobile' => '0501234567']);

        try {
            app(DataRetentionService::class)->requestErasure($tenant, 'طلب هاتفي');
            $this->fail('نُفِّذ محوٌ غير مستحقّ');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('2028-12-31', $e->errors()['tenant'][0]);
        }

        $this->assertSame('0501234567', $tenant->fresh()->mobile, 'مُحيت بيانات غير مستحقّة');

        $entry = DB::table('activity_log')->where('event', 'erasure_refused')->first();
        $this->assertNotNull($entry, 'رُفض الطلب بلا تسجيل — فلا إثبات أن النظام ردّ');

        $properties = json_decode((string) $entry->properties, true);
        $this->assertSame('2028-12-31', $properties['eligible_from']);
        $this->assertSame('طلب هاتفي', $properties['note']);
    }

    public function test_an_erasure_request_with_an_active_contract_is_refused_for_that_reason(): void
    {
        $tenant = $this->tenant(['2026-01-01', '2027-12-31'], active: true);

        $this->expectExceptionMessageMatches('/عقد نشط/');
        app(DataRetentionService::class)->requestErasure($tenant);
    }

    public function test_an_erasure_request_past_the_period_is_executed(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501234567']);

        app(DataRetentionService::class)->requestErasure($tenant);

        $this->assertNull($tenant->fresh()->mobile);
        $this->assertNotNull($tenant->fresh()->anonymized_at);
        $this->assertSame(0, DB::table('activity_log')->where('event', 'erasure_refused')->count());
    }

    public function test_the_refusal_survives_a_later_erasure(): void
    {
        // سجل الامتثال لا يُمحى مع البيانات: الرفض إثباتٌ أن النظام ردّ،
        // والتنقية تمسّ القيم لا القيود.
        $tenant = $this->tenant(['2021-06-01', '2021-12-31']);

        try {
            app(DataRetentionService::class)->requestErasure($tenant, 'طلب أول');
        } catch (ValidationException) {
            // مرفوض كما هو متوقَّع
        }

        Carbon::setTestNow('2027-06-01');
        app(DataRetentionService::class)->requestErasure($tenant->fresh());

        $requests = app(DataSubjectService::class)->requestHistory($tenant->fresh());

        $this->assertCount(2, $requests, 'ضاع أحد القيدين');
        $this->assertSame(['نُفِّذ المحو', 'رُفض'], $requests->pluck('outcome')->all());
    }

    // ─── تنقية سجل الحركات ───────────────────────────

    public function test_erasing_redacts_the_values_in_the_historical_log(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);

        // تعديلان سابقان: السجل يحمل القيمة القديمة والجديدة لكلٍّ
        $tenant->update(['mobile' => '0501111111', 'email' => 'first@example.com']);
        $tenant->update(['mobile' => '0502222222', 'address' => 'حيّ النرجس']);

        app(DataRetentionService::class)->anonymize($tenant->fresh());

        $log = $this->decodedLog();

        foreach (['0501111111', '0502222222', 'first@example.com', 'حيّ النرجس'] as $secret) {
            $this->assertStringNotContainsString(
                $secret,
                $log,
                "بقي «{$secret}» في سجل الحركات بعد المحو"
            );
        }
    }

    public function test_redaction_keeps_the_audit_skeleton(): void
    {
        // الغرض ليس إفراغ الجدول: من عدّل وأيّ حقل ومتى يبقى، وتُستبدل
        // القيمة وحدها. حذفُ القيود كان سيُفقد تاريخ التدقيق ومعه قيد
        // المحو نفسه.
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501111111']);

        $before = DB::table('activity_log')->where('subject_type', Tenant::class)->count();

        app(DataRetentionService::class)->anonymize($tenant->fresh());

        $after = DB::table('activity_log')->where('subject_type', Tenant::class)->count();

        $this->assertGreaterThan($before, $after, 'نقصت القيود بدل أن تُنقّى');
        $this->assertStringContainsString(DataRetentionService::REDACTION_MARK, $this->decodedLog());
        $this->assertStringContainsString('mobile', $this->decodedLog(), 'ضاع اسم الحقل مع قيمته');
    }

    public function test_redaction_leaves_other_tenants_alone(): void
    {
        $erased = $this->tenant(['2019-01-01', '2019-12-31'], code: 'T-ONE');
        $erased->update(['mobile' => '0501111111']);

        $other = Tenant::create(['code' => 'T-TWO', 'type' => 'individual', 'name' => 'آخر', 'status' => 'active']);
        $other->update(['mobile' => '0509999999']);

        app(DataRetentionService::class)->anonymize($erased->fresh());

        $this->assertSame('0509999999', $other->fresh()->mobile);
        $this->assertStringContainsString('0509999999', $this->decodedLog(), 'نُقّيت قيود مستأجر آخر');
    }

    public function test_redaction_is_idempotent(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501111111']);

        $retention = app(DataRetentionService::class);
        $retention->anonymize($tenant->fresh());

        $this->assertSame(
            0,
            $retention->redactActivityLog($tenant->fresh()),
            'أعاد تنقية ما هو منقّى — يعني أن علامة التنقية نفسها تُنقّى'
        );
    }

    // ─── الشاشة ──────────────────────────────────────

    public function test_the_screen_shows_what_is_held_and_offers_the_export(): void
    {
        $this->loginAsSuperAdmin();
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501234567']);

        Livewire::test(TenantDataSubject::class, ['tenant' => $tenant->fresh()])
            ->assertSee('0501234567')
            ->assertSee('نسخة بيانات صاحب البيانات')
            ->assertSee('تصدير PDF');
    }

    public function test_the_export_produces_a_real_pdf(): void
    {
        $this->loginAsSuperAdmin();
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501234567', 'address' => 'حيّ النرجس']);

        // المسار كاملاً عبر الكومبوننت حتى بايتات الملف: تصيير الـ PDF
        // في الاختبار بمعزل عن الكومبوننت كان سيُثبت أن القالب يعمل،
        // ولا يُثبت أن الزرّ يُنتج شيئاً.
        $component = Livewire::test(TenantDataSubject::class, ['tenant' => $tenant->fresh()]);
        $bytes = $this->bodyOf($component->instance()->exportPdf(app(DataSubjectService::class)));

        $this->assertSame('%PDF', substr($bytes, 0, 4), 'ليس ملف PDF صالحاً');
        $this->assertGreaterThan(1000, strlen($bytes), 'ملف أصغر من أن يكون سليماً');
    }

    public function test_the_export_is_closed_without_the_permission(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $this->actingAs($this->userWith(['tenants.view']));

        $component = Livewire::test(TenantDataSubject::class, ['tenant' => $tenant->fresh()]);

        $this->assertNull(
            $component->instance()->exportPdf(app(DataSubjectService::class)),
            'أنتج التصدير وثيقةً بلا صلاحية tenants.data_subject'
        );
    }

    public function test_the_screen_refuses_an_erasure_and_shows_the_reason(): void
    {
        $this->loginAsSuperAdmin();
        $tenant = $this->tenant(['2023-01-01', '2023-12-31']);
        $tenant->update(['mobile' => '0501234567']);

        Livewire::test(TenantDataSubject::class, ['tenant' => $tenant->fresh()])
            ->call('confirmErasure')
            ->set('erasureNote', 'طلب بريدي')
            ->call('requestErasure')
            ->assertDispatched('notify')
            ->assertSet('confirmingErasure', false);

        $this->assertSame('0501234567', $tenant->fresh()->mobile);
        $this->assertSame(1, DB::table('activity_log')->where('event', 'erasure_refused')->count());
    }

    public function test_the_screen_needs_the_anonymize_permission_to_erase(): void
    {
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);
        $tenant->update(['mobile' => '0501234567']);
        $this->actingAs($this->userWith(['tenants.view', 'tenants.data_subject']));

        Livewire::test(TenantDataSubject::class, ['tenant' => $tenant->fresh()])
            ->call('requestErasure');

        $this->assertSame(
            '0501234567',
            $tenant->fresh()->mobile,
            'مُحيت معرّفات بصلاحية الوصول وحدها'
        );
    }

    public function test_the_route_is_closed_without_its_own_permission(): void
    {
        // tenants.view يملكها العارض ومشرف الصيانة، والنسخة تجمع كل ما
        // يُحفظ عن شخص في وثيقة واحدة — فلا تُفتح بها.
        $this->actingAs($this->userWith(['tenants.view']));
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);

        $this->get(route('tenants.data-subject', $tenant))->assertForbidden();
    }

    public function test_the_route_opens_with_the_permission(): void
    {
        $this->actingAs($this->userWith(['tenants.view', 'tenants.data_subject']));
        $tenant = $this->tenant(['2019-01-01', '2019-12-31']);

        $this->get(route('tenants.data-subject', $tenant))->assertOk();
    }

    // ─── التهيئة ─────────────────────────────────────

    /** يقرأ جسم الاستجابة سواء أكانت ملفاً ثنائياً أم تدفقاً */
    private function bodyOf($response): string
    {
        if ($response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return (string) file_get_contents($response->getFile()->getPathname());
        }

        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function decodedLog(): string
    {
        return DB::table('activity_log')
            ->pluck('properties')
            ->map(fn ($p) => json_encode(json_decode((string) $p, true), JSON_UNESCAPED_UNICODE))
            ->implode("\n");
    }

    private function userWith(array $permissions): User
    {
        $this->ensurePermissionsExist();

        $role = Role::firstOrCreate(
            ['name' => 'partial-'.md5(implode(',', $permissions)), 'guard_name' => 'web'],
            ['description' => 'دور اختبار']
        );
        $role->syncPermissions($permissions);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);

        return $user;
    }

    /**
     * @param  array{0: string, 1: string}  $dates
     */
    private function tenant(array $dates, bool $active = false, string $code = 'T-DS'): Tenant
    {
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
            'code' => $code, 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    $dates[0],
            endDate:      $dates[1],
            billingCycle: 'annually',
            totalAmount:  12000,
            vatRate:      0,
        ));

        if (! $active) {
            $contract->update(['status' => 'ended']);
        }

        return $tenant->fresh();
    }
}
