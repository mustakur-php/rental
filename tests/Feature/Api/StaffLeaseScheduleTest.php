<?php

namespace Tests\Feature\Api;

use App\Domains\Company\Models\Company;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Models\User;
use App\Support\Api\IdempotencyKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * أقساط الملاك في الـ API: قراءةً وتسجيلَ دفعة.
 *
 * وهذه ليست دفعات المستأجرين بصياغةٍ أخرى: ما يدفعه المكتب لا ما
 * يُحصَّل منه، بلا صفّ في جدول payments وبلا قيد معاكس. فتُختبر على
 * حدة، ويُختبر معها ما لا يُشبه نظيرَه — خصوصاً الآيبان المشفَّر الذي
 * يفكّه الـ cast عند القراءة فيخرج نصّاً صريحاً في أي مخرَجٍ غير مُقيَّد.
 */
class StaffLeaseScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePermissionsExist();
        RateLimiter::clear('');
    }

    // ─── القراءة ─────────────────────────────────────

    public function test_the_list_returns_owner_schedules(): void
    {
        $schedule = $this->ownerSchedule();
        $token = $this->tokenFor($this->userWith(['payments.view']), ['payments.view']);

        $this->apiAs($token)->getJson('/api/v1/staff/lease-schedules')
            ->assertOk()
            ->assertJsonPath('data.0.id', $schedule->id)
            ->assertJsonPath('data.0.amounts.remaining', '60000.00')
            ->assertJsonPath('data.0.lease.owner_name', 'مالك');
    }

    public function test_the_owner_iban_never_leaves_the_server(): void
    {
        // ‼ owner_iban مشفَّر في مكانه (CMP-02)، و cast المشفَّر يفكّه عند
        // القراءة — فأي مخرَجٍ يمرّ على الموديل كاملاً يُصدّر حساباً
        // بنكياً يُحوَّل إليه المال. القائمة الصريحة في المورد هي الحارس،
        // وهذا الاختبار هو ما يُسقط أول من يستبدلها بـ $this->resource.
        $schedule = $this->ownerSchedule('SA4420000001234567891234');
        $token = $this->tokenFor($this->userWith(['payments.view']), ['payments.view']);

        $response = $this->apiAs($token)->getJson('/api/v1/staff/lease-schedules')->assertOk();

        $this->assertStringNotContainsString('SA4420000001234567891234', $response->getContent());
        $this->assertStringNotContainsString('owner_iban', $response->getContent());
    }

    public function test_an_archived_lease_is_excluded_unless_asked_for(): void
    {
        $schedule = $this->ownerSchedule();
        $schedule->lease->update(['archived_at' => now()]);

        $token = $this->tokenFor($this->userWith(['payments.view']), ['payments.view']);

        $this->apiAs($token)->getJson('/api/v1/staff/lease-schedules')
            ->assertOk()->assertJsonCount(0, 'data');

        $this->apiAs($token)->getJson('/api/v1/staff/lease-schedules?include_archived=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.lease.is_archived', true);
    }

    public function test_reading_needs_the_payments_view_ability(): void
    {
        $this->ownerSchedule();
        $token = $this->tokenFor($this->userWith(['payments.view', 'properties.view']), ['properties.view']);

        $this->apiAs($token)->getJson('/api/v1/staff/lease-schedules')->assertForbidden();
    }

    // ─── تسجيل الدفعة ────────────────────────────────

    public function test_a_payment_moves_the_schedule(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)
            ->postJson("/api/v1/staff/lease-schedules/{$schedule->id}/payments",
                $this->body(['amount' => 20000]))
            ->assertCreated()
            ->assertJsonPath('data.amounts.paid', '20000.00')
            ->assertJsonPath('data.status', 'partial')
            ->assertJsonPath('replayed', false);

        $this->assertSame('40000.00', (string) $schedule->refresh()->remaining_amount);
    }

    public function test_an_unapproved_method_is_refused_here_too(): void
    {
        // المفردة واحدة في المسارين (FIN-09)، ولا يفتح مسار الملاك باباً
        // خلفياً لما أُغلق في مسار المستأجرين.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)
            ->postJson("/api/v1/staff/lease-schedules/{$schedule->id}/payments",
                $this->body(['payment_method' => 'cheque']))
            ->assertStatus(422)->assertJsonValidationErrors('payment_method');

        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_an_amount_beyond_the_remainder_is_refused(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)
            ->postJson("/api/v1/staff/lease-schedules/{$schedule->id}/payments",
                $this->body(['amount' => 60001]))
            ->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_the_same_key_twice_pays_once(): void
    {
        // ‼ الخطر الحقيقي في هذا المسار: لا صفّ دفعة يُنشأ، فالإعادة
        // تُضيف إلى paid_amount مباشرةً. دفعةٌ مزدوجة هنا لا تظهر كصفّين
        // مكرّرين يلفتان النظر — تظهر كرقمٍ واحد خاطئ.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);
        $body = $this->body(['amount' => 20000, 'idempotency_key' => 'owner-pay-001']);
        $url = "/api/v1/staff/lease-schedules/{$schedule->id}/payments";

        $this->apiAs($token)->postJson($url, $body)->assertCreated();
        $this->apiAs($token)->postJson($url, $body)->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame('20000.00', (string) $schedule->refresh()->paid_amount);
        $this->assertSame(1, IdempotencyKey::count());
    }

    public function test_two_different_keys_pay_twice(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);
        $url = "/api/v1/staff/lease-schedules/{$schedule->id}/payments";

        $this->apiAs($token)->postJson($url, $this->body(['amount' => 20000, 'idempotency_key' => 'owner-pay-001']))
            ->assertCreated();
        $this->apiAs($token)->postJson($url, $this->body(['amount' => 20000, 'idempotency_key' => 'owner-pay-002']))
            ->assertCreated();

        $this->assertSame('40000.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_a_key_is_not_shared_across_the_two_payment_paths(): void
    {
        // المفتاح واحد في جدولٍ واحد الآن. فلو لم يكن مربوطاً بكيانه
        // لأعاد تسجيلُ دفعة مالك نتيجةَ دفعة مستأجر بالمفتاح نفسه —
        // أي رداً عن سجلٍّ آخر تماماً.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);
        $url = "/api/v1/staff/lease-schedules/{$schedule->id}/payments";

        $this->apiAs($token)->postJson($url, $this->body(['amount' => 10000, 'idempotency_key' => 'shared-key-1']))
            ->assertCreated();

        $replay = $this->apiAs($token)->postJson($url, $this->body(['idempotency_key' => 'shared-key-1']))
            ->assertOk();

        $this->assertSame($schedule->id, $replay->json('data.id'));
        $this->assertArrayHasKey('amounts', $replay->json('data'));
    }

    public function test_the_key_is_required(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $body = $this->body();
        unset($body['idempotency_key']);

        $this->apiAs($token)
            ->postJson("/api/v1/staff/lease-schedules/{$schedule->id}/payments", $body)
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_a_read_only_token_cannot_pay(): void
    {
        $schedule = $this->ownerSchedule();
        $token = $this->tokenFor($this->userWith(['payments.view', 'payments.create']), ['payments.view']);

        $this->apiAs($token)
            ->postJson("/api/v1/staff/lease-schedules/{$schedule->id}/payments", $this->body())
            ->assertForbidden();

        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_paying_is_throttled_tighter_than_reading(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $read = $this->apiAs($token)->getJson('/api/v1/staff/lease-schedules');
        $write = $this->apiAs($token)->postJson(
            "/api/v1/staff/lease-schedules/{$schedule->id}/payments", $this->body(['amount' => 10]));

        $this->assertSame('120', $read->headers->get('X-RateLimit-Limit'));
        $this->assertSame('20', $write->headers->get('X-RateLimit-Limit'));
    }

    public function test_paying_without_a_token_is_unauthorized(): void
    {
        $schedule = $this->ownerSchedule();

        $this->postJson("/api/v1/staff/lease-schedules/{$schedule->id}/payments", $this->body())
            ->assertUnauthorized();
    }

    // ─── التهيئة ─────────────────────────────────────

    /** @return array{0:string,1:PropertyLeaseSchedule} */
    private function staffAndSchedule(array $permissions): array
    {
        return [
            $this->tokenFor($this->userWith($permissions), $permissions),
            $this->ownerSchedule(),
        ];
    }

    private function body(array $overrides = []): array
    {
        return array_merge([
            'amount' => 10000,
            'payment_method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
            'reference_number' => 'TRX-700',
            'idempotency_key' => 'key-'.bin2hex(random_bytes(6)),
        ], $overrides);
    }

    private function tokenFor(User $user, array $abilities): string
    {
        return $user->createToken('ج', $abilities)->plainTextToken;
    }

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

    private function ownerSchedule(?string $iban = null): PropertyLeaseSchedule
    {
        $company = Company::firstOrCreate(['code' => 'C-LS'], ['name' => 'شركة', 'status' => 'active']);

        $property = Property::firstOrCreate(['code' => 'P-LS'], [
            'company_id' => $company->id, 'name' => 'عقار مستأجَر',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);

        $lease = PropertyLease::create([
            'property_id' => $property->id, 'owner_name' => 'مالك',
            'owner_iban' => $iban,
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_amount' => 60000, 'vat_rate' => 0, 'vat_amount' => 0,
            'total_with_vat' => 60000, 'payment_cycle' => 'annually',
            'installments_count' => 1, 'status' => 'active',
        ]);

        return PropertyLeaseSchedule::create([
            'property_lease_id' => $lease->id, 'installment_no' => 1,
            'due_date' => now()->addDays(10)->toDateString(),
            'amount' => 60000, 'paid_amount' => 0,
            'remaining_amount' => 60000, 'status' => 'pending',
        ]);
    }
}
