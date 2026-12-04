<?php

namespace Tests\Feature\Payments;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Enums\PaymentMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * مفردة طرق الدفع محصورة في المعتمد، والعرض متسامح مع القديم (FIN-09).
 *
 * قرار المستخدم: المعتمد اثنان — حوالة بنكية ونقداً.
 *
 * والحصر لا يعني كسر ما سبق: الصفوف القديمة تحمل cheque و online و
 * other، وهي وقائع مالية مسجَّلة لا أخطاء إدخال. فالاختبار يُثبت
 * الأمرين معاً: الكتابة الجديدة تُرفض خارج المعتمد، والصفّ القديم
 * يُعرض ولا يُسقط الشاشة.
 */
class PaymentMethodVocabularyTest extends TestCase
{
    use RefreshDatabase;

    private PaymentSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSchedule();
    }

    // ─── الحصر على الكتابة ───────────────────────────

    public function test_the_approved_methods_are_exactly_two(): void
    {
        $this->assertSame(['bank_transfer', 'cash'], PaymentMethod::values());
    }

    #[DataProvider('approvedMethods')]
    public function test_an_approved_method_is_accepted(string $method): void
    {
        app(RegisterPaymentAction::class)->execute([
            'payment_schedule_id' => $this->schedule->id,
            'amount'              => 100,
            'payment_method'      => $method,
            'paid_at'             => now()->toDateString(),
        ]);

        $this->assertDatabaseHas('payments', ['method' => $method]);
    }

    public static function approvedMethods(): array
    {
        return [['bank_transfer'], ['cash']];
    }

    #[DataProvider('rejectedMethods')]
    public function test_an_unapproved_method_is_refused_by_the_action(?string $method): void
    {
        // الفعل هو الحدّ الذي تمرّ به كل كتابة — الشاشة اليوم والـ API غداً.
        try {
            app(RegisterPaymentAction::class)->execute([
                'payment_schedule_id' => $this->schedule->id,
                'amount'              => 100,
                'payment_method'      => $method,
                'paid_at'             => now()->toDateString(),
            ]);
            $this->fail('قُبلت طريقة دفعٍ غير معتمدة: '.var_export($method, true));
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('payment_method', $e->errors());
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public static function rejectedMethods(): array
    {
        return [
            'طريقة ملغاة'   => ['cheque'],
            'طريقة ملغاة ٢' => ['online'],
            'سلّة «أخرى»'   => ['other'],
            'نصّ حرّ'        => ['حوالة'],
            'فارغ'          => [''],
            'غائب'          => [null],
        ];
    }

    public function test_the_refusal_leaves_the_schedule_untouched(): void
    {
        // ما يحمي هنا هو DB::transaction لا موضع الفحص: نقلتُ الفحص بعد
        // تحديث القسط فبقي الاختبار أخضر، لأن الاستثناء يُرجِع المعاملة
        // كلها. فالاختبار لا يُثبت موضع الحارس — بل يُثبت أن الكتابة
        // داخل معاملة، فلو أُخرجت منها لاحقاً لسقط هنا.
        $before = $this->schedule->fresh();

        try {
            app(RegisterPaymentAction::class)->execute([
                'payment_schedule_id' => $this->schedule->id,
                'amount'              => 100,
                'payment_method'      => 'cheque',
                'paid_at'             => now()->toDateString(),
            ]);
        } catch (ValidationException) {
        }

        $after = $this->schedule->fresh();

        $this->assertEquals($before->paid_amount, $after->paid_amount);
        $this->assertEquals($before->remaining_amount, $after->remaining_amount);
        $this->assertSame($before->status, $after->status);
    }

    // ─── التسامح في العرض ────────────────────────────

    public function test_a_legacy_value_is_named_and_marked_unapproved(): void
    {
        $this->assertSame('شيك (طريقة غير معتمدة)', PaymentMethod::describe('cheque'));
        $this->assertSame('دفع إلكتروني (طريقة غير معتمدة)', PaymentMethod::describe('online'));
    }

    public function test_an_unknown_value_is_shown_as_it_is_rather_than_thrown(): void
    {
        $this->assertSame('كريبتو (طريقة غير معتمدة)', PaymentMethod::describe('كريبتو'));
        $this->assertSame('—', PaymentMethod::describe(null));
        $this->assertSame('—', PaymentMethod::describe(''));
    }

    public function test_an_approved_value_is_named_plainly(): void
    {
        $this->assertSame('حوالة بنكية', PaymentMethod::describe('bank_transfer'));
        $this->assertSame('نقداً', PaymentMethod::describe('cash'));
    }

    public function test_a_screen_renders_a_legacy_row_without_falling(): void
    {
        // المهمّ ليس أن describe لا ترمي بل أن الشاشة لا تسقط: صفٌّ
        // قديمٌ واحد كان يكفي لإسقاط صفحة العقد كلها لو حُصر النوع cast.
        Payment::create([
            'code'                => 'PAY-LEGACY',
            'contract_id'         => $this->schedule->contract_id,
            'payment_schedule_id' => $this->schedule->id,
            'tenant_id'           => $this->schedule->contract->tenant_id,
            'unit_id'             => $this->schedule->contract->unit_id,
            'property_id'         => $this->schedule->contract->unit->property_id,
            'amount'              => 100,
            'payment_date'        => now()->toDateString(),
            'method'              => 'cheque',
            'status'              => 'registered',
        ]);

        $this->loginAsSuperAdmin();

        \Livewire\Livewire::test(
            \App\Livewire\Contracts\ContractSchedule::class,
            ['contract' => $this->schedule->contract]
        )->assertOk()->assertSee('شيك (طريقة غير معتمدة)');
    }

    public function test_a_reversal_keeps_the_original_method_even_if_unapproved(): void
    {
        // القيد المعاكس يصف دفعةً وقعت فعلاً، فإجباره على طريقةٍ معتمدة
        // يجعل تصحيح شيكٍ قديم ظاهراً حوالةً بنكية — تزييفٌ للواقعة.
        $original = Payment::create([
            'code'                => 'PAY-OLD',
            'contract_id'         => $this->schedule->contract_id,
            'payment_schedule_id' => $this->schedule->id,
            'tenant_id'           => $this->schedule->contract->tenant_id,
            'unit_id'             => $this->schedule->contract->unit_id,
            'property_id'         => $this->schedule->contract->unit->property_id,
            'amount'              => 100,
            'payment_date'        => now()->toDateString(),
            'method'              => 'cheque',
            'status'              => 'registered',
        ]);

        $reversal = app(\App\Domains\Payment\Actions\ReversePaymentAction::class)
            ->execute($original->id, 'شيك مرتجع');

        $this->assertSame('cheque', $reversal->method);
    }

    // ─── قوائم الاختيار ──────────────────────────────

    public function test_the_choice_list_offers_only_the_approved_methods(): void
    {
        $this->loginAsSuperAdmin();

        \Livewire\Livewire::test(
            \App\Livewire\Contracts\ContractSchedule::class,
            ['contract' => $this->schedule->contract]
        )
            // القائمة داخل المودال، فلا تُرسم قبل فتحه
            ->call('openPaymentModal', $this->schedule->id)
            ->assertSee('حوالة بنكية')
            ->assertDontSee('<option value="cheque">', false)
            ->assertDontSee('<option value="other">', false);
    }

    // ─── التهيئة ─────────────────────────────────────

    private function seedSchedule(): void
    {
        $company  = Company::create(['code' => 'C-PM', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-PM', 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-PM', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-PM', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    now()->toDateString(),
            endDate:      now()->addYear()->toDateString(),
            billingCycle: 'monthly',
            totalAmount:  12000,
            vatRate:      0,
        ));

        $this->schedule = $contract->paymentSchedules()->orderBy('due_date')->firstOrFail();
    }
}
