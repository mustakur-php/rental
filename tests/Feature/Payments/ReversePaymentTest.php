<?php

namespace Tests\Feature\Payments;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Actions\ReversePaymentAction;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Enums\PaymentStatus;
use App\Livewire\Contracts\ContractSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * تصحيح دفعة بقيد معاكس (FIN-08).
 *
 * لم يكن للنظام أي مسار لتصحيح دفعة: خطأ إدخال واحد دائم. والاختبار
 * الأهم هنا ليس «أُنشئ صفّ» بل أن القسط والتقارير تعود لما كانت
 * عليه قبل الدفعة الخطأ بالضبط — لأن الدفعة لا تعيش وحدها.
 */
class ReversePaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_reversing_a_payment_returns_the_schedule_to_its_previous_state(): void
    {
        $schedule = $this->seedSchedule();
        $before   = $schedule->only(['paid_amount', 'remaining_amount', 'status']);

        $payment = $this->register($schedule, 5000);

        $this->assertEquals(5000.0, (float) $schedule->fresh()->paid_amount);

        app(ReversePaymentAction::class)->execute($payment->id, 'سُجّلت على العقد الخطأ');

        $after = $schedule->fresh();

        $this->assertEquals(0.0, (float) $after->paid_amount, 'لم يُسحب المبلغ من القسط');
        $this->assertEquals(
            (float) $before['remaining_amount'],
            (float) $after->remaining_amount,
            'المتبقي لم يعد لما كان عليه'
        );
        $this->assertNull($after->paid_at);
    }

    public function test_the_original_payment_stays_in_the_ledger(): void
    {
        // الفرق بين القيد المعاكس والإلغاء: الأصل لا يُحذف ولا يُعدَّل
        // مبلغه. من يراجع السجل يرى ما سُجِّل خطأً، لا سجلاً نظيفاً
        // يُخفي أن خطأً وقع.
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        app(ReversePaymentAction::class)->execute($payment->id, 'مبلغ خاطئ');

        $original = $payment->fresh();

        $this->assertEquals(5000.0, (float) $original->amount, 'عُدِّل مبلغ الدفعة الأصل');
        $this->assertSame(PaymentStatus::Reversed, $original->status);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_the_reversal_entry_is_negative_and_points_at_its_origin(): void
    {
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        $reversal = app(ReversePaymentAction::class)->execute($payment->id, 'شيك مرتجع');

        $this->assertEquals(-5000.0, (float) $reversal->amount);
        $this->assertSame(PaymentStatus::Reversal, $reversal->status);
        $this->assertSame($payment->id, $reversal->reverses_payment_id);
        $this->assertSame('شيك مرتجع', $reversal->reversal_reason);
        $this->assertSame($payment->id, $reversal->reversedPayment->id);

        // مجموع الدفعات على القسط صفر: القيد يُلغي أثر أصله حسابياً
        $this->assertEquals(0.0, (float) Payment::where('payment_schedule_id', $schedule->id)->sum('amount'));
    }

    public function test_a_reversed_payment_drops_out_of_every_registered_sum(): void
    {
        // كل استعلام في النظام يُرشّح على 'registered'. والاختبار يُثبت
        // أن الطرفين يسقطان منه معاً، فلا يحتاج أي تقرير تعديلاً.
        $schedule = $this->seedSchedule();
        $kept     = $this->register($schedule, 1000);
        $wrong    = $this->register($schedule, 4000);

        app(ReversePaymentAction::class)->execute($wrong->id, 'خطأ إدخال');

        $registered = Payment::where('payment_schedule_id', $schedule->id)
            ->where('status', PaymentStatus::Registered->value)
            ->sum('amount');

        $this->assertEquals(1000.0, (float) $registered);
        $this->assertEquals(1000.0, (float) $schedule->fresh()->paid_amount);
        $this->assertSame('partial', $schedule->fresh()->status->value);
        $this->assertEquals(1, Payment::where('id', $kept->id)->where('status', 'registered')->count());
    }

    public function test_reversing_restores_an_overdue_status_instead_of_hiding_the_debt(): void
    {
        // أخطر حالة في البند. قسطٌ مرّ تاريخه وانقضت فترة سماحه،
        // سُدِّد خطأً ثم صُحِّح: لو كُتبت عليه pending لاختفى دينٌ
        // حقيقي من تقرير التقادم ومن التنبيهات — أي أن تصحيح خطأ
        // إدخال يُنتج خطأً مالياً أكبر منه.
        Carbon::setTestNow('2026-09-01');

        $schedule = $this->seedSchedule(dueDate: '2026-01-01');
        $schedule->update(['status' => 'overdue', 'grace_period_days' => 5]);

        $payment = $this->register($schedule, 5000);
        $this->assertSame('paid', $schedule->fresh()->status->value);

        app(ReversePaymentAction::class)->execute($payment->id, 'سُجّلت على قسط آخر');

        $this->assertSame(
            'overdue',
            $schedule->fresh()->status->value,
            'عاد القسط pending فاختفى دينٌ متأخر من التقادم والتنبيهات'
        );

        Carbon::setTestNow();
    }

    public function test_a_payment_cannot_be_reversed_twice(): void
    {
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        app(ReversePaymentAction::class)->execute($payment->id, 'الأول');

        try {
            app(ReversePaymentAction::class)->execute($payment->id, 'الثاني');
            $this->fail('عُكِست الدفعة مرتين');
        } catch (ValidationException) {
            // متوقَّع
        }

        $this->assertDatabaseCount('payments', 2);
        $this->assertEquals(0.0, (float) $schedule->fresh()->paid_amount, 'خُصم المبلغ مرتين');
    }

    public function test_a_reversal_entry_cannot_itself_be_reversed(): void
    {
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);
        $reversal = app(ReversePaymentAction::class)->execute($payment->id, 'سبب');

        $this->expectException(ValidationException::class);

        app(ReversePaymentAction::class)->execute($reversal->id, 'عكس العكس');
    }

    public function test_a_reason_is_required(): void
    {
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        try {
            app(ReversePaymentAction::class)->execute($payment->id, '   ');
            $this->fail('قُبل تصحيح بلا سبب');
        } catch (ValidationException) {
            // متوقَّع
        }

        $this->assertDatabaseCount('payments', 1);
        $this->assertEquals(5000.0, (float) $schedule->fresh()->paid_amount);
    }

    public function test_the_whole_reversal_is_one_transaction(): void
    {
        // القيد والحالة والقسط ثلاث كتابات: فشلٌ بعد الأولى يترك
        // قيداً معاكساً ودفعةً أصلٍ ما زالت registered، فيُخصم المبلغ
        // من القسط مرتين عند أول إعادة حساب.
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        PaymentSchedule::saving(function () {
            throw new \RuntimeException('فشل مُحقَن');
        });

        try {
            app(ReversePaymentAction::class)->execute($payment->id, 'سبب');
        } catch (\Throwable) {
            // متوقَّع
        }

        PaymentSchedule::flushEventListeners();

        $this->assertSame(
            1,
            Payment::count(),
            'بقي قيد معاكس بعد فشل الكتابة — فالعملية ليست ذرّية'
        );
        $this->assertSame('registered', $payment->fresh()->status->value);
    }

    // ─── عبر الشاشة ──────────────────────────────────

    public function test_the_screen_reverses_a_payment_and_closes_the_modal(): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        Livewire::test(ContractSchedule::class, ['contract' => $schedule->contract])
            ->call('openReverseModal', $payment->id)
            ->assertSet('showReverseModal', true)
            ->set('reversalReason', 'سُجّلت على العقد الخطأ')
            ->call('reversePayment')
            ->assertHasNoErrors()
            ->assertSet('showReverseModal', false)
            ->assertDispatched('notify');

        $this->assertSame(PaymentStatus::Reversed, $payment->fresh()->status);
        $this->assertEquals(0.0, (float) $schedule->fresh()->paid_amount);
    }

    public function test_the_screen_shows_the_action_error_on_the_reason_field(): void
    {
        // مفاتيح أخطاء الفعل ('reason') ليست مفاتيح الواجهة. لو لم
        // تُعَد تسميتها، لظهر المودال بلا رسالة ولبدا الزر معطوباً.
        $this->loginAsSuperAdmin();
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        Livewire::test(ContractSchedule::class, ['contract' => $schedule->contract])
            ->call('openReverseModal', $payment->id)
            ->set('reversalReason', '')
            ->call('reversePayment')
            ->assertHasErrors(['reversalReason'])
            ->assertSet('showReverseModal', true);

        $this->assertDatabaseCount('payments', 1);
    }

    public function test_reversing_from_the_screen_requires_the_edit_permission(): void
    {
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        $this->loginWithPaymentPermissions(['payments.view', 'payments.create', 'contracts.view']);

        Livewire::test(ContractSchedule::class, ['contract' => $schedule->contract])
            ->set('reversingPaymentId', $payment->id)
            ->set('reversalReason', 'بلا صلاحية')
            ->call('reversePayment');

        $this->assertSame(
            'registered',
            $payment->fresh()->status->value,
            'صُحِّحت دفعة بلا صلاحية payments.edit'
        );
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_the_reverse_button_is_hidden_without_the_permission(): void
    {
        $schedule = $this->seedSchedule();
        $this->register($schedule, 5000);

        $this->loginWithPaymentPermissions(['payments.view', 'payments.create', 'contracts.view']);
        $html = Livewire::test(ContractSchedule::class, ['contract' => $schedule->contract])->html();

        $this->assertStringNotContainsString('openReverseModal(', $html, 'ظهر زر التصحيح بلا صلاحية');

        $this->loginAsSuperAdmin();
        $html = Livewire::test(ContractSchedule::class, ['contract' => $schedule->contract])->html();

        $this->assertStringContainsString('wire:click="openReverseModal(', $html, 'اختفى زر التصحيح للمصرَّح له');
    }

    public function test_an_already_reversed_payment_shows_no_reverse_button(): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->seedSchedule();
        $payment  = $this->register($schedule, 5000);

        app(ReversePaymentAction::class)->execute($payment->id, 'سبب');

        $html = Livewire::test(ContractSchedule::class, ['contract' => $schedule->contract])->html();

        // صفّان معروضان (الأصل والقيد) وصفر أزرار تصحيح
        $this->assertStringNotContainsString('openReverseModal(', $html);
        $this->assertStringContainsString('قيد تصحيح', $html);
        $this->assertStringContainsString('مُصحَّحة', $html);
    }

    // ─── التهيئة ─────────────────────────────────────

    private function loginWithPaymentPermissions(array $permissions): void
    {
        $this->ensurePermissionsExist();

        $role = \Spatie\Permission\Models\Role::firstOrCreate(
            ['name' => 'rev_'.md5(implode(',', $permissions)), 'guard_name' => 'web'],
            ['description' => 'دور اختباري']
        );
        $role->syncPermissions($permissions);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $user = \App\Models\User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $this->actingAs($user);
    }

    private function register(PaymentSchedule $schedule, float $amount): Payment
    {
        return app(RegisterPaymentAction::class)->execute([
            'payment_schedule_id' => $schedule->id,
            'amount'              => $amount,
            'payment_method'      => 'bank_transfer',
            'paid_at'             => now()->toDateString(),
            'reference_number'    => 'TRX-'.Payment::count(),
        ]);
    }

    private function seedSchedule(string $dueDate = '2026-06-01'): PaymentSchedule
    {
        $company  = Company::create(['code' => 'C-RV', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-RV', 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-RV', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-RV', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    $dueDate,
            endDate:      Carbon::parse($dueDate)->addYear()->subDay()->toDateString(),
            billingCycle: 'annually',
            totalAmount:  5000,
            vatRate:      0,
        ));

        return $contract->paymentSchedules()->firstOrFail();
    }
}
