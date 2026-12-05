<?php

namespace Tests\Feature\Payments;

use App\Domains\Company\Models\Company;
use App\Domains\Property\Actions\RegisterLeasePaymentAction;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Livewire\Payments\LeaseSchedulesIndex;
use App\Support\Api\IdempotencyKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * الفعل المالي لدفعات الملاك، بعد إخراجه من طبقة العرض.
 *
 * كان هذا المنطق داخل LeaseSchedulesIndex بينما نظيره للمستأجرين في فعلٍ
 * منذ البداية (ARC-06). وأثر ذلك لم يكن نظرياً: حين وُضع حصر مفردة طرق
 * الدفع (FIN-09) في RegisterPaymentAction، لم يكن لمسار الملاك فعلٌ
 * يرثه، فاحتاج حارساً ثانياً في التريت — حارسان لقاعدةٍ واحدة، يتباعدان
 * عند أول تعديلٍ يُطبَّق على أحدهما.
 *
 * فما يُختبر هنا ليس «هل يعمل الفعل» بل «هل الحراسة صارت فيه»: ينادى
 * مباشرةً بلا شاشة ولا طلب، لأن مُنادِيَه غداً قد لا يكون أيّهما.
 */
class RegisterLeasePaymentActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_payment_moves_the_schedule_to_partial(): void
    {
        $schedule = $this->ownerSchedule();

        $updated = app(RegisterLeasePaymentAction::class)->execute($this->data($schedule, ['amount' => 20000]));

        $this->assertSame('20000.00', (string) $updated->paid_amount);
        $this->assertSame('40000.00', (string) $updated->remaining_amount);
        $this->assertSame('partial', $updated->status);
        $this->assertNull($updated->paid_at, 'paid_at لا يُضبط إلا عند السداد الكامل');
    }

    public function test_paying_the_remainder_closes_the_schedule(): void
    {
        $schedule = $this->ownerSchedule();

        $updated = app(RegisterLeasePaymentAction::class)->execute($this->data($schedule, ['amount' => 60000]));

        $this->assertSame('paid', $updated->status);
        $this->assertSame('0.00', (string) $updated->remaining_amount);
        $this->assertNotNull($updated->paid_at);
    }

    public function test_the_payment_method_vocabulary_is_now_guarded_inside_the_action(): void
    {
        // ‼ هذا هو مكسب الاستخراج. قبله كان هذا الحصر في التريت وحده،
        // فأي مُنادٍ لا يمرّ بالشاشة — والـ API أوّلهم — كان يكتب «شيك».
        $schedule = $this->ownerSchedule();

        $this->expectException(ValidationException::class);

        app(RegisterLeasePaymentAction::class)->execute($this->data($schedule, [
            'payment_method' => 'cheque',
        ]));
    }

    public function test_an_amount_beyond_the_remainder_is_refused(): void
    {
        $schedule = $this->ownerSchedule();

        try {
            app(RegisterLeasePaymentAction::class)->execute($this->data($schedule, ['amount' => 60001]));
            $this->fail('قُبل مبلغ أكبر من المتبقي');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    public function test_a_zero_or_negative_amount_is_refused(): void
    {
        // لم يكن هذا الفحص في الكومبوننت أصلاً — كان يعتمد على قاعدة
        // min:0.01 في التريت. فمُنادٍ آخر كان يُمرّر سالباً فيُنقص المدفوع.
        $schedule = $this->ownerSchedule();

        $this->expectException(ValidationException::class);

        app(RegisterLeasePaymentAction::class)->execute($this->data($schedule, ['amount' => -500]));
    }

    public function test_an_idempotency_key_is_recorded_against_the_schedule(): void
    {
        $schedule = $this->ownerSchedule();

        app(RegisterLeasePaymentAction::class)->execute($this->data($schedule, [
            'idempotency_key' => str_repeat('b', 64),
        ]));

        $stored = IdempotencyKey::firstOrFail();
        $this->assertSame(PropertyLeaseSchedule::class, $stored->subject_type);
        $this->assertSame($schedule->id, $stored->subject_id);
    }

    public function test_the_screen_path_writes_no_key(): void
    {
        // الشاشة لا تُمرّر مفتاحاً، ولا يجوز أن يُصطنع لها واحد: مفتاحٌ
        // لكل نقرة يملأ الجدول بصفوفٍ لا تُقرأ أبداً.
        $schedule = $this->ownerSchedule();

        app(RegisterLeasePaymentAction::class)->execute($this->data($schedule));

        $this->assertSame(0, IdempotencyKey::count());
    }

    // ─── الشاشة ما زالت تعمل بعد الاستخراج ───────────

    public function test_the_owner_screen_still_registers_through_the_action(): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->ownerSchedule();

        Livewire::test(LeaseSchedulesIndex::class)
            ->call('openPaymentModal', $schedule->id)
            ->set('paymentForm.amount', 15000)
            ->set('paymentForm.payment_method', 'cash')
            ->set('paymentForm.paid_at', now()->toDateString())
            ->set('paymentForm.reference_number', 'TRX-1')
            ->call('registerPayment')
            ->assertHasNoErrors();

        $this->assertSame('15000.00', (string) $schedule->refresh()->paid_amount);
        $this->assertSame('cash', $schedule->payment_method);
    }

    public function test_the_owner_screen_still_shows_the_amount_error_on_its_own_field(): void
    {
        // الفعل يرمي بمفتاح 'amount' والواجهة تقرأ 'paymentForm.amount'.
        // إعادة الرسم هي ما يجعل الخطأ يظهر تحت الحقل لا في العدم —
        // وهي أول ما يسقط بصمت عند استخراجٍ متعجّل.
        $this->loginAsSuperAdmin();
        $schedule = $this->ownerSchedule();

        Livewire::test(LeaseSchedulesIndex::class)
            ->call('openPaymentModal', $schedule->id)
            ->set('paymentForm.amount', 60001)
            ->set('paymentForm.payment_method', 'cash')
            ->set('paymentForm.paid_at', now()->toDateString())
            ->set('paymentForm.reference_number', 'TRX-1')
            ->call('registerPayment')
            ->assertHasErrors('paymentForm.amount');

        $this->assertSame('0.00', (string) $schedule->refresh()->paid_amount);
    }

    // ─── التهيئة ─────────────────────────────────────

    private function data(PropertyLeaseSchedule $schedule, array $overrides = []): array
    {
        return array_merge([
            'property_lease_schedule_id' => $schedule->id,
            'amount' => 10000,
            'payment_method' => 'bank_transfer',
            'paid_at' => now()->toDateString(),
            'reference_number' => 'TRX-1',
            'notes' => null,
        ], $overrides);
    }

    private function ownerSchedule(): PropertyLeaseSchedule
    {
        $company = Company::create(['code' => 'C-LA', 'name' => 'شركة', 'status' => 'active']);

        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-LA', 'name' => 'عقار مستأجَر',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);

        $lease = PropertyLease::create([
            'property_id' => $property->id, 'owner_name' => 'مالك',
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
