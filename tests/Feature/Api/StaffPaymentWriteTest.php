<?php

namespace Tests\Feature\Api;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Models\User;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * نقاط الكتابة المالية في الـ API.
 *
 * ما يُختبر هنا ثلاثة أشياء مختلفة، وخلطها هو ما يجعل اختبار الكتابة
 * يبدو وافياً وهو ناقص —
 *
 *   ١ — أن المتحكّم لا يكتب بنفسه. الحارس على مفردة طرق الدفع والقفل
 *       على القسط وحساب المتبقّي كلها داخل RegisterPaymentAction،
 *       ومتحكّمٌ يُدرِج صفّاً بنفسه يرث منها صفراً ويبدو مكافئاً تماماً.
 *
 *   ٢ — أن الإعادة لا تُضاعف المال. الجوّال يُعيد الإرسال حين ينقطع
 *       الرد، وهذا سلوكٌ صحيح من العميل لا خطأ.
 *
 *   ٣ — أن الكتابة محروسة بقدرةٍ وصلاحية معاً كالقراءة، وأن التصحيح
 *       يطلب payments.edit لا payments.create.
 */
class StaffPaymentWriteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ensurePermissionsExist();
        RateLimiter::clear('');
    }

    // ─── المسار يمرّ بالفعل المالي ───────────────────

    public function test_a_registered_payment_moves_the_schedule_not_just_the_payments_table(): void
    {
        // الإدراج وحده لا يُثبت شيئاً: لو كتب المتحكّم صفّاً بنفسه لظهر
        // في جدول الدفعات ولبقي القسط كما هو. تحديثُ القسط هو أثر الفعل.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $response = $this->apiAs($token)->postJson('/api/v1/staff/payments', $this->body($schedule, [
            'amount' => 500,
        ]));

        $response->assertCreated()->assertJsonPath('data.amount', '500.00');

        $schedule->refresh();
        $this->assertSame('500.00', (string) $schedule->paid_amount);
        $this->assertSame('partial', (string) $schedule->status->value);
    }

    public function test_paying_the_remainder_closes_the_schedule(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $this->body($schedule, [
            'amount' => (float) $schedule->remaining_amount,
        ]))->assertCreated();

        $schedule->refresh();
        $this->assertSame('paid', (string) $schedule->status->value);
        $this->assertSame('0.00', (string) $schedule->remaining_amount);
    }

    public function test_an_amount_beyond_the_remainder_is_refused_and_writes_nothing(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $this->body($schedule, [
            'amount' => (float) $schedule->remaining_amount + 1,
        ]))->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertSame(0, Payment::count());
        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_an_unapproved_payment_method_is_refused(): void
    {
        // مفردة FIN-09 تسري على التطبيق كما تسري على الشاشة: «شيك»
        // طريقةٌ غير معتمدة بقرارك، ولا يفتح الـ API باباً خلفياً لها.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $this->body($schedule, [
            'payment_method' => 'cheque',
        ]))->assertStatus(422)->assertJsonValidationErrors('payment_method');

        $this->assertSame(0, Payment::count());
    }

    public function test_a_reference_number_is_required_as_it_is_on_the_screen(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $body = $this->body($schedule);
        unset($body['reference_number']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $body)
            ->assertStatus(422)->assertJsonValidationErrors('reference_number');
    }

    // ─── منع التكرار ─────────────────────────────────

    public function test_the_same_key_twice_registers_one_payment(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);
        $body = $this->body($schedule, ['amount' => 300, 'idempotency_key' => 'field-visit-91']);

        $first = $this->apiAs($token)->postJson('/api/v1/staff/payments', $body);
        $first->assertCreated()->assertJsonPath('replayed', false);

        $second = $this->apiAs($token)->postJson('/api/v1/staff/payments', $body);
        $second->assertOk()->assertJsonPath('replayed', true);

        $this->assertSame(1, Payment::count());
        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame('300.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_a_replay_is_not_decided_by_the_body_but_by_the_key(): void
    {
        // العميل الذي يُعيد الإرسال قد يُرسل الجسم نفسه؛ والذي يُسجّل
        // دفعةً ثانيةً حقيقية يُولّد مفتاحاً جديداً. فلو كان الفصل
        // بالمحتوى لامتنعت دفعتان متطابقتان مشروعتان.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 100, 'idempotency_key' => 'visit-0001']))->assertCreated();

        $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 100, 'idempotency_key' => 'visit-0002']))->assertCreated();

        $this->assertSame(2, Payment::count());
        $this->assertSame('200.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_one_staff_members_key_never_returns_another_staff_members_payment(): void
    {
        // ‼ المفتاح نصٌّ يختاره العميل. «invoice-1» من موظفَين مختلفَين
        // طلبان مختلفان، ولو خُزّن خاماً لأعاد أحدهما دفعة الآخر — دفعةً
        // على عقدٍ قد لا يملك حتى رؤيته.
        [$tokenA, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);
        $tokenB = $this->tokenFor(
            $this->userWith(['payments.view', 'payments.create'], 'other@example.com'),
            ['payments.view', 'payments.create']
        );

        $a = $this->apiAs($tokenA)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 100, 'idempotency_key' => 'invoice-1']));
        $a->assertCreated();

        $b = $this->apiAs($tokenB)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 100, 'idempotency_key' => 'invoice-1']));

        $b->assertCreated()->assertJsonPath('replayed', false);
        $this->assertNotSame($a->json('data.id'), $b->json('data.id'));
        $this->assertSame(2, Payment::count());
    }

    public function test_the_key_is_required(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $body = $this->body($schedule);
        unset($body['idempotency_key']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $body)
            ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');

        $this->assertSame(0, Payment::count());
    }

    public function test_the_database_itself_refuses_a_duplicate_key(): void
    {
        // ‼ هذا هو الحارس، والفحص في المتحكّم تحسينٌ فوقه. وقد أثبتُّ
        // ذلك بطفرة: إزالة القيد الفريد من المهاجرة أبقت كل اختبارٍ آخر
        // أخضر، لأن حزمة الاختبارات متسلسلة فلا تُحاكي طلبَين متزامنين
        // — وهما بالضبط الحالة التي من أجلها وُضع القيد.
        //
        // فالمُختبَر هنا الضمانة نفسها لا أثرها: صفّان بالمفتاح نفسه
        // يُرفضان على مستوى المحرّك. من يحذف السطر من المهاجرة لتبسيطٍ
        // ظاهري يسقط هنا، لا بعد شهرٍ في مطابقةٍ بنكية.
        $schedule = $this->schedule();
        $key = str_repeat('a', 64);

        app(RegisterPaymentAction::class)->execute([
            'payment_schedule_id' => $schedule->id,
            'amount' => 100, 'payment_method' => 'cash',
            'paid_at' => now()->toDateString(), 'reference_number' => 'A',
            'idempotency_key' => $key,
        ]);

        $this->expectException(QueryException::class);

        app(RegisterPaymentAction::class)->execute([
            'payment_schedule_id' => $schedule->id,
            'amount' => 100, 'payment_method' => 'cash',
            'paid_at' => now()->toDateString(), 'reference_number' => 'B',
            'idempotency_key' => $key,
        ]);
    }

    public function test_a_replay_costs_a_read_not_a_failed_write(): void
    {
        // القيد الفريد هو الحارس، وهذا السطر تحسين. أثبتُّ ذلك بطفرة:
        // تعطيل الفحص المسبق أبقى كل الاختبارات خضراء، لأن الالتقاط
        // يُعيد الدفعة نفسها. فالاختبار الذي يُثبّته ليس اختبارَ صحة بل
        // اختبارُ كلفة: الإعادة من جوّالٍ على شبكة متقطّعة هي الحالة
        // المتوقَّعة لا الاستثناء، وتركُها تفتح معاملةً وتقفل صفّ القسط
        // وتُدرج إدراجاً فاشلاً في كل مرة ثمنٌ يُدفع على المسار الساخن.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);
        $body = $this->body($schedule, ['amount' => 50, 'idempotency_key' => 'retry-0001']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $body)->assertCreated();

        // المرصود هو المعاملة لا الاستعلام: لارافيل لا يُطلق حدث الاستعلام
        // للاستعلامات الفاشلة (logQuery لا يُبلَغ بعد رمي QueryException)،
        // فالإدراج المرفوض غير مرئي أصلاً. وبدء المعاملة مرئيّ دائماً،
        // وهو المقياس الصحيح هنا: الإعادة يجب ألّا تفتح معاملةً تقفل صفّ
        // القسط ثم تتراجع.
        $transactions = 0;
        Event::listen(TransactionBeginning::class, function () use (&$transactions) {
            $transactions++;
        });

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $body)->assertOk();

        $this->assertSame(0, $transactions, 'الإعادة فتحت معاملةً وتراجعت بدل أن تقرأ');
    }

    public function test_validation_messages_reach_the_phone_in_arabic(): void
    {
        // التطبيق يعرض ما يصله كما يصله. ورسالةٌ إنجليزية واحدة وسط
        // العربية تظهر للمحاسب في الميدان كعطبٍ لا كتحقّق — ولارافيل
        // يُنتجها افتراضاً لكل قاعدةٍ لم تُخصَّص رسالتها.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $errors = $this->apiAs($token)->postJson('/api/v1/staff/payments', [
            'payment_schedule_id' => $schedule->id,
            'amount' => 'ليس رقماً',
            'payment_method' => 'bank_transfer',
            'paid_at' => 'ليس تاريخاً',
            'reference_number' => str_repeat('x', 200),
            'idempotency_key' => 'short',
        ])->assertStatus(422)->json('errors');

        foreach ($errors as $field => $messages) {
            $this->assertMatchesRegularExpression(
                '/\p{Arabic}/u',
                $messages[0],
                "رسالة الحقل {$field} ليست بالعربية: {$messages[0]}"
            );
        }

        $this->assertNotEmpty($errors);
    }

    public function test_the_raw_key_is_not_stored(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['idempotency_key' => 'field-visit-91']))->assertCreated();

        $this->assertDatabaseMissing('idempotency_keys', ['key' => 'field-visit-91']);

        $stored = \App\Support\Api\IdempotencyKey::firstOrFail();
        $this->assertSame(64, strlen($stored->key));
        $this->assertSame(Payment::first()->id, $stored->subject_id);
    }

    public function test_the_screen_path_still_writes_without_a_key(): void
    {
        // القيد الفريد يسمح بأي عدد من NULL. لو لم يكن كذلك لتعطّلت
        // الشاشة من الدفعة الثانية — ولا علاقة للشاشة بالـ API أصلاً.
        $schedule = $this->schedule();

        app(RegisterPaymentAction::class)->execute([
            'payment_schedule_id' => $schedule->id,
            'amount' => 100, 'payment_method' => 'cash',
            'paid_at' => now()->toDateString(), 'reference_number' => 'A',
        ]);

        app(RegisterPaymentAction::class)->execute([
            'payment_schedule_id' => $schedule->id,
            'amount' => 100, 'payment_method' => 'cash',
            'paid_at' => now()->toDateString(), 'reference_number' => 'B',
        ]);

        $this->assertSame(2, Payment::count());
    }

    // ─── التفويض ─────────────────────────────────────

    public function test_a_read_only_token_cannot_write(): void
    {
        $user = $this->userWith(['payments.view', 'payments.create']);
        $token = $this->tokenFor($user, ['payments.view']);
        $schedule = $this->schedule();

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $this->body($schedule))
            ->assertForbidden();

        $this->assertSame(0, Payment::count());
    }

    public function test_an_ability_without_the_permission_cannot_write(): void
    {
        // الرمز صدر أمس وسُحبت الصلاحية اليوم: الصلاحية هي الحدّ الأعلى
        // دائماً، ولا ينتظر سحبُها البحثَ عن الرموز وإلغاءها.
        $user = $this->userWith(['payments.view', 'payments.create']);
        $token = $this->tokenFor($user, ['payments.view', 'payments.create']);
        $schedule = $this->schedule();

        $user->roles->first()->revokePermissionTo('payments.create');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->apiAs($token)->postJson('/api/v1/staff/payments', $this->body($schedule))
            ->assertForbidden();

        $this->assertSame(0, Payment::count());
    }

    public function test_writing_without_a_token_is_unauthorized(): void
    {
        $schedule = $this->schedule();

        $this->postJson('/api/v1/staff/payments', $this->body($schedule))
            ->assertUnauthorized();
    }

    public function test_write_endpoints_are_throttled_tighter_than_reads(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $read = $this->apiAs($token)->getJson('/api/v1/staff/payments');
        $write = $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 10]));

        $this->assertSame('120', $read->headers->get('X-RateLimit-Limit'));
        $this->assertSame('20', $write->headers->get('X-RateLimit-Limit'));
    }

    // ─── التصحيح بقيد معاكس ──────────────────────────

    public function test_a_reversal_cancels_the_payment_and_restores_the_schedule(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create', 'payments.edit']);

        $id = $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 400]))->json('data.id');

        $this->apiAs($token)->postJson("/api/v1/staff/payments/{$id}/reverse", [
            'reason' => 'مبلغ خاطئ عند الإدخال',
        ])->assertCreated()->assertJsonPath('data.reverses_payment_id', $id);

        $this->assertSame('-400.00', (string) Payment::where('reverses_payment_id', $id)->first()->amount);
        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_a_reversal_needs_payments_edit_not_payments_create(): void
    {
        // التقسيم قرارٌ قائم في الشاشة: المحاسب والمدير يُصحّحان، ومن
        // يُسجّل فقط لا يُصحّح. اختلافه بين الشاشة والتطبيق يعني بابين
        // مختلفين للفعل نفسه.
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create']);

        $id = $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 400]))->json('data.id');

        $this->apiAs($token)->postJson("/api/v1/staff/payments/{$id}/reverse", [
            'reason' => 'مبلغ خاطئ',
        ])->assertForbidden();

        $this->assertSame(1, Payment::count());
    }

    public function test_a_payment_is_not_reversed_twice(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create', 'payments.edit']);

        $id = $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 400]))->json('data.id');

        $this->apiAs($token)->postJson("/api/v1/staff/payments/{$id}/reverse", ['reason' => 'خطأ'])
            ->assertCreated();

        $this->apiAs($token)->postJson("/api/v1/staff/payments/{$id}/reverse", ['reason' => 'خطأ ثانٍ'])
            ->assertStatus(422);

        $this->assertSame(1, Payment::where('reverses_payment_id', $id)->count());
    }

    public function test_a_reversal_without_a_reason_is_refused(): void
    {
        [$token, $schedule] = $this->staffAndSchedule(['payments.view', 'payments.create', 'payments.edit']);

        $id = $this->apiAs($token)->postJson('/api/v1/staff/payments',
            $this->body($schedule, ['amount' => 400]))->json('data.id');

        $this->apiAs($token)->postJson("/api/v1/staff/payments/{$id}/reverse", ['reason' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('reason');

        $this->assertSame(1, Payment::count());
    }

    // ─── التهيئة ─────────────────────────────────────

    /** @return array{0:string,1:PaymentSchedule} */
    private function staffAndSchedule(array $permissions): array
    {
        $user = $this->userWith($permissions);

        return [$this->tokenFor($user, $permissions), $this->schedule()];
    }

    private function tokenFor(User $user, array $abilities): string
    {
        return $user->createToken('ج', $abilities)->plainTextToken;
    }

    private function body(PaymentSchedule $schedule, array $overrides = []): array
    {
        return array_merge([
            'payment_schedule_id' => $schedule->id,
            'amount' => 100,
            'payment_method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
            'reference_number' => 'TRX-9001',
            'idempotency_key' => 'key-'.bin2hex(random_bytes(6)),
        ], $overrides);
    }

    private function schedule(): PaymentSchedule
    {
        $company = Company::firstOrCreate(['code' => 'C-W'], ['name' => 'شركة', 'status' => 'active']);

        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-W', 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);

        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-W', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);

        $tenant = Tenant::create([
            'code' => 'T-W', 'type' => 'individual', 'name' => 'مستأجر',
            'status' => 'active', 'national_id' => '1098234567',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId: $tenant->id,
            unitId: $unit->id,
            startDate: now()->toDateString(),
            endDate: now()->addYear()->toDateString(),
            billingCycle: 'monthly',
            totalAmount: 12000,
            vatRate: 0,
        ));

        return PaymentSchedule::where('contract_id', $contract->id)->orderBy('installment_no')->firstOrFail();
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
}
