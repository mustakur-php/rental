<?php

namespace Tests\Feature\Api;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * التفويض في الـ API: قدرةُ الرمز وصلاحيةُ الدور معاً.
 *
 * هذا قلب التصميم، وهو ما لا يُثبته إلا اختبار: كلٌّ من الفحصين يبدو
 * كافياً وحده، والنقص لا يظهر في الاستعمال العادي بل في الحالة التي
 * يُبنى عليها الأمان —
 *
 *   صلاحيةٌ بلا قدرة  = رمزٌ ضُيّق عمداً (جوّال مفقود) يجب أن يُرفض.
 *   قدرةٌ بلا صلاحية  = رمزٌ صدر أمس وسُحبت الصلاحية اليوم، يجب أن يُرفض.
 *
 * والرموز حقيقية تمرّ على الطبقة كلها، وapiAs تُنظّف حالة الحارس بين
 * الطلبات — بلا ذلك يُوثَّق الطلب الثاني بالرمز الأول فيمرّ الاختبار
 * كاذباً.
 */
class StaffAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePermissionsExist();
    }

    // ─── التقاطع ─────────────────────────────────────

    public function test_both_the_permission_and_the_ability_open_the_door(): void
    {
        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties')
            ->assertOk();
    }

    public function test_a_permission_without_the_ability_is_refused(): void
    {
        // الموظف يملك الصلاحية، والرمز ضُيّق عمداً. هذه هي الحالة التي
        // تجعل سرقة الجهاز أقلّ من سرقة كلمة المرور — ولو سقط هذا
        // الفحص لصار كل رمزٍ بقوة صاحبه كاملةً.
        $user  = $this->userWith(['properties.view', 'tenants.view']);
        $token = $user->createToken('جوّال محدود', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/tenants')
            ->assertForbidden()
            ->assertJsonPath('permission', 'tenants.view')
            ->assertJsonPath('message', 'الرمز لا يملك هذه القدرة.');
    }

    public function test_an_ability_whose_permission_was_revoked_is_refused(): void
    {
        // الرمز صدر وهو يملك القدرة، ثم سُحبت الصلاحية من الدور. الصلاحية
        // هي الحدّ الأعلى وتُقرأ لحظة الطلب، فالسحب يسري فوراً بلا أن
        // يُبحث عن الرموز القائمة ويُلغى كلٌّ منها.
        $user  = $this->userWith(['properties.view', 'tenants.view']);
        $token = $user->createToken('ج', ['properties.view', 'tenants.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/tenants')
            ->assertOk();

        $this->revoke($user, 'tenants.view');

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/tenants')
            ->assertForbidden()
            ->assertJsonPath('message', 'الدور لا يملك هذه الصلاحية.');
    }

    public function test_deactivating_the_account_closes_every_token_at_once(): void
    {
        // التعطيل يجب أن يسري فوراً لا عند انتهاء الرمز بعد تسعين يوماً.
        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/properties')->assertOk();

        $user->update(['status' => 'inactive']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties')
            ->assertForbidden()
            ->assertJsonPath('message', 'الحساب معطَّل.');
    }

    #[DataProvider('guardedEndpoints')]
    public function test_every_endpoint_is_guarded_by_its_own_permission(string $path, string $permission): void
    {
        // رمزٌ يملك قدرةً واحدة لا تخصّ هذه النقطة: لو تُركت نقطةٌ بـ
        // auth:sanctum وحدها لمرّت هنا — و«أي موظف مُوثَّق» ليس تفويضاً.
        $user  = $this->userWith(['maintenance.view']);
        $token = $user->createToken('ج', ['maintenance.view']);

        $this->apiAs($token->plainTextToken)->getJson($path)->assertForbidden();

        $allowed = $this->userWith([$permission], 'allowed@example.com');
        $ok      = $allowed->createToken('ج', [$permission]);

        $this->apiAs($ok->plainTextToken)->getJson($path)->assertOk();
    }

    public static function guardedEndpoints(): array
    {
        return [
            'العقارات'   => ['/api/v1/staff/properties', 'properties.view'],
            'الوحدات'    => ['/api/v1/staff/units', 'units.view'],
            'المستأجرون' => ['/api/v1/staff/tenants', 'tenants.view'],
            'العقود'     => ['/api/v1/staff/contracts', 'contracts.view'],
            'الدفعات'    => ['/api/v1/staff/payments', 'payments.view'],
        ];
    }

    // ─── المخرَج ─────────────────────────────────────

    public function test_the_identifier_is_absent_for_a_role_that_only_views_tenants(): void
    {
        // tenants.view يملكها العارض ومشرف الصيانة، وهما لا يحتاجان
        // المعرّف. فيُشترط له ما تُشترط له نسخة صاحب البيانات (CMP-03).
        $this->tenantWithId();

        $user  = $this->userWith(['tenants.view']);
        $token = $user->createToken('ج', ['tenants.view']);

        $response = $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/tenants');

        $response->assertOk();
        $this->assertStringNotContainsString('1098234567', $response->getContent());
        $this->assertArrayNotHasKey('national_id', $response->json('data.0'));
    }

    public function test_the_identifier_appears_for_a_role_that_may_see_it(): void
    {
        $this->tenantWithId();

        $user  = $this->userWith(['tenants.view', 'tenants.data_subject']);
        $token = $user->createToken('ج', ['tenants.view', 'tenants.data_subject']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/tenants')
            ->assertOk()
            ->assertJsonPath('data.0.national_id', '1098234567');
    }

    public function test_a_narrowed_token_hides_the_identifier_even_from_a_permitted_user(): void
    {
        // الموظف يملك الصلاحية، والرمز لا يملك القدرة. المخرَج يفحص
        // الاثنين كما يفحصهما الحارس — بلا ذلك يصير تضييق الرمز وهمياً
        // في الحقل الذي يهمّ أكثر من غيره.
        $this->tenantWithId();

        $user  = $this->userWith(['tenants.view', 'tenants.data_subject']);
        $token = $user->createToken('جوّال محدود', ['tenants.view']);

        $response = $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/tenants');

        $response->assertOk();
        $this->assertStringNotContainsString('1098234567', $response->getContent());
    }

    public function test_the_fingerprint_never_appears(): void
    {
        $tenant = $this->tenantWithId();

        $user  = $this->userWith(['tenants.view', 'tenants.data_subject']);
        $token = $user->createToken('ج', ['tenants.view', 'tenants.data_subject']);

        $response = $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/tenants');

        $this->assertNotNull($tenant->national_id_hash, 'لا بصمة — الاختبار لا يُثبت شيئاً');
        $this->assertStringNotContainsString($tenant->national_id_hash, $response->getContent());
    }

    public function test_the_payload_carries_exactly_the_declared_keys(): void
    {
        // المخرَج عقدٌ لا انعكاسٌ للجدول: عمودٌ يُضاف غداً لا يجب أن
        // يظهر للعميل بلا قرار. وهذا الاختبار هو ما يجعل ذلك صحيحاً.
        $this->tenantWithId();

        $user  = $this->userWith(['tenants.view']);
        $token = $user->createToken('ج', ['tenants.view']);

        $row = $this->apiAs($token->plainTextToken)->getJson('/api/v1/staff/tenants')->json('data.0');

        $this->assertSame([
            'id', 'code', 'type', 'name', 'status', 'mobile', 'email',
            'nationality', 'company_name', 'commercial_registration',
            'is_archived', 'is_anonymized', 'created_at',
        ], array_keys($row));
    }

    // ─── الترقيم والفلاتر ───────────────────────────

    public function test_the_page_size_is_capped(): void
    {
        // بلا حدٍّ أعلى يُطلب مئة ألف صفّ في طلبٍ واحد — وهو أسهل ما
        // يُفعل بـ API مفتوح.
        $this->propertiesCount(5);

        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $meta = $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties?per_page=100000')
            ->assertOk()
            ->json('meta');

        $this->assertSame(100, $meta['per_page']);
    }

    public function test_an_absurd_page_size_falls_back_to_the_default(): void
    {
        $this->propertiesCount(2);

        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $meta = $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties?per_page=0')
            ->json('meta');

        $this->assertSame(25, $meta['per_page']);
    }

    public function test_a_filter_survives_into_the_next_page_link(): void
    {
        // بلا appends تفقد الصفحة الثانية الفلتر، فيرى العميل نتائج
        // لم يطلبها ويظنّ الفلتر معطوباً.
        $this->propertiesCount(4);

        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $next = $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties?per_page=2&status=active')
            ->json('links.next');

        $this->assertStringContainsString('status=active', (string) $next);
    }

    public function test_archived_rows_are_excluded_by_default_and_included_on_request(): void
    {
        $kept = $this->propertiesCount(2);
        $kept[0]->update(['archived_at' => now()]);

        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties')
            ->assertJsonCount(1, 'data');

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties?include_archived=1')
            ->assertJsonCount(2, 'data');
    }

    public function test_a_single_record_can_be_read_by_id(): void
    {
        $property = $this->propertiesCount(1)[0];

        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties/'.$property->id)
            ->assertOk()
            ->assertJsonPath('data.code', $property->code);
    }

    public function test_a_missing_record_is_a_json_404_not_an_html_page(): void
    {
        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties/999999')
            ->assertNotFound()
            ->assertHeader('content-type', 'application/json');
    }

    public function test_the_payment_method_label_tolerates_a_retired_value(): void
    {
        // صفٌّ قديم بطريقة غير معتمدة (FIN-09) لا يجب أن يُسقط المخرَج
        $contract = $this->contract();

        \App\Domains\Payment\Models\Payment::create([
            'code' => 'PAY-OLD-API', 'contract_id' => $contract->id,
            'payment_schedule_id' => $contract->paymentSchedules()->firstOrFail()->id,
            'tenant_id' => $contract->tenant_id, 'unit_id' => $contract->unit_id,
            'property_id' => $contract->unit->property_id,
            'amount' => 100, 'payment_date' => now()->toDateString(),
            'method' => 'cheque', 'status' => 'registered',
        ]);

        $user  = $this->userWith(['payments.view']);
        $token = $user->createToken('ج', ['payments.view']);

        $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/payments')
            ->assertOk()
            ->assertJsonPath('data.0.method', 'cheque')
            ->assertJsonPath('data.0.method_label', 'شيك (طريقة غير معتمدة)');
    }

    public function test_the_read_endpoints_are_rate_limited(): void
    {
        // مجموعة api في لارافيل ١١ وما بعده لا تحمل throttle افتراضاً،
        // فكانت النقاط بلا حدٍّ إلا الدخول — ورمزٌ واحد يضرب نقطةً
        // بالتوازي يُسقط الموقع (pm.max_children = 5).
        $user  = $this->userWith(['properties.view']);
        $token = $user->createToken('ج', ['properties.view']);

        $headers = $this->apiAs($token->plainTextToken)
            ->getJson('/api/v1/staff/properties')
            ->assertOk()
            ->headers;

        $this->assertTrue(
            $headers->has('X-RateLimit-Limit'),
            'لا ترويسة حدٍّ — النقطة غير مكبوحة'
        );
        $this->assertSame('120', $headers->get('X-RateLimit-Limit'));
    }

    public function test_the_limit_is_per_token_not_per_user(): void
    {
        // موظف له جوّال ولوحي: استهلاك أحدهما لا يجب أن يُعطّل الآخر،
        // ورمزٌ مسروق يُحدّ وحده.
        $user   = $this->userWith(['properties.view']);
        $phone  = $user->createToken('جوّال', ['properties.view']);
        $tablet = $user->createToken('لوحي', ['properties.view']);

        $first = $this->apiAs($phone->plainTextToken)
            ->getJson('/api/v1/staff/properties')
            ->headers->get('X-RateLimit-Remaining');

        $second = $this->apiAs($tablet->plainTextToken)
            ->getJson('/api/v1/staff/properties')
            ->headers->get('X-RateLimit-Remaining');

        $this->assertSame($first, $second, 'الرمزان يتشاركان حدّاً واحداً');
    }

    // ─── التهيئة ─────────────────────────────────────

    /** @param array<int,string> $permissions */
    private function userWith(array $permissions, string $email = 'staff@example.com'): User
    {
        $role = Role::firstOrCreate(['name' => 'r-'.md5($email), 'guard_name' => 'web']);
        $role->syncPermissions(Permission::whereIn('name', $permissions)->get());

        $user = User::factory()->create([
            'email' => $email, 'password' => 'secret-password', 'status' => 'active',
        ]);
        $user->assignRole($role);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    private function revoke(User $user, string $permission): void
    {
        $user->roles->first()->revokePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function tenantWithId(): Tenant
    {
        return Tenant::create([
            'code' => 'T-API', 'type' => 'individual', 'name' => 'مستأجر',
            'status' => 'active', 'national_id' => '1098234567',
        ])->fresh();
    }

    /** @return array<int,Property> */
    private function propertiesCount(int $count): array
    {
        $company = Company::firstOrCreate(['code' => 'C-API'], ['name' => 'شركة', 'status' => 'active']);

        $made = [];

        for ($i = 1; $i <= $count; $i++) {
            $made[] = Property::create([
                'company_id' => $company->id, 'code' => 'P-API-'.$i, 'name' => 'عقار '.$i,
                'type' => 'residential', 'status' => 'active',
            ]);
        }

        return $made;
    }

    private function contract()
    {
        $property = $this->propertiesCount(1)[0];
        $unit     = Unit::create([
            'property_id' => $property->id, 'code' => 'U-API', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);
        $tenant = $this->tenantWithId();

        return app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    now()->toDateString(),
            endDate:      now()->addYear()->toDateString(),
            billingCycle: 'monthly',
            totalAmount:  12000,
            vatRate:      0,
        ));
    }
}
