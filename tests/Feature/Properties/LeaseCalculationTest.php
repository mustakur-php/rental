<?php

namespace Tests\Feature\Properties;

use App\Domains\Company\Models\Company;
use App\Domains\Property\Models\Property;
use App\Livewire\Properties\PropertyIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * حساب عقد المالك — توصيف السلوك القائم قبل إخراجه من الكومبوننت.
 *
 * نحو 450 سطراً من الحساب المالي (مدة العقد، الإجمالي، الضريبة، عدد
 * الأقساط، التصاعد السنوي، الجدول اليدوي) تسكن داخل PropertyIndex،
 * ولم يكن عليها إلا اختبار واحد يغطّي أبسط مسار: بلا تصاعد ولا يدوي
 * ولا ضريبة. تحريك هذا الحساب بلا شبكة يعني تغيير أرقام العقود دون
 * أن يعترض أحد.
 *
 * هذه الاختبارات تُثبّت المخرجات كما هي اليوم — لا كما ينبغي أن تكون.
 * أي اختلاف في الحساب بعد الهيكلة يسقط هنا.
 */
class LeaseCalculationTest extends TestCase
{
    use RefreshDatabase;

    private function company(): Company
    {
        return Company::firstOrCreate(
            ['code' => 'C-LC'],
            ['name' => 'شركة الحساب', 'status' => 'active']
        );
    }

    /** يبني كومبوننتاً بعقد مالك جاهز للتعبئة */
    private function leaseForm(array $overrides = [])
    {
        $this->loginAsSuperAdmin();

        $form = array_merge([
            'company_id'          => $this->company()->id,
            'code'                => 'P-'.substr(md5(serialize($overrides)), 0, 8),
            'name'                => 'عقار',
            'type'                => 'commercial_complex',
            'ownership_type'      => 'leased',
            'status'              => 'active',
            'owner_name'          => 'مالك',
            'lease_start_date'    => '2026-01-01',
            'lease_end_date'      => '2026-12-31',
            'lease_annual_rent'   => 120000,
            'lease_payment_cycle' => 'monthly',
            'lease_vat_rate'      => 0,
        ], $overrides);

        $component = Livewire::test(PropertyIndex::class);
        foreach ($form as $key => $value) {
            $component->set("form.{$key}", $value);
        }

        return $component;
    }

    // ───────────── المعاينة المعروضة قبل الحفظ ─────────────

    public function test_a_one_year_monthly_lease_previews_twelve_installments(): void
    {
        $c = $this->leaseForm();

        $this->assertSame(12, $c->viewData('leaseDurationMonths'));
        $this->assertEquals(120000.0, $c->viewData('computedLeaseTotalAmount'));
        $this->assertEquals(0.0, $c->viewData('computedLeaseVatAmount'));
        $this->assertEquals(120000.0, $c->viewData('computedLeaseTotalWithVat'));
        $this->assertSame(12, $c->viewData('leaseInstallmentsPreviewCount'));
        $this->assertEquals(10000.0, $c->viewData('leaseInstallmentsPreviewAmount'));
    }

    public function test_vat_is_added_on_top_of_the_rent_not_extracted_from_it(): void
    {
        // 120,000 إيجار + 15% = 138,000. لو كانت الضريبة مستخرجةً من
        // المبلغ لكان الإجمالي 120,000 والأساس 104,347.83 — فرق جوهري.
        $c = $this->leaseForm(['lease_vat_rate' => 15]);

        $this->assertEquals(120000.0, $c->viewData('computedLeaseTotalAmount'));
        $this->assertEquals(18000.0, $c->viewData('computedLeaseVatAmount'));
        $this->assertEquals(138000.0, $c->viewData('computedLeaseTotalWithVat'));
        $this->assertEquals(11500.0, $c->viewData('leaseInstallmentsPreviewAmount'));
    }

    public static function cycles(): array
    {
        //            الدورة            أشهر  عدد الأقساط لسنة  قيمة القسط
        return [
            'شهري'       => ['monthly',        12, 10000.0],
            'شهرين'      => ['two_months',      6, 20000.0],
            'ربع سنوي'   => ['quarterly',       4, 30000.0],
            'نصف سنوي'   => ['semi_annually',   2, 60000.0],
            'سنوي'       => ['annually',        1, 120000.0],
        ];
    }

    #[DataProvider('cycles')]
    public function test_each_payment_cycle_splits_the_year_as_expected(
        string $cycle,
        int $expectedCount,
        float $expectedAmount
    ): void {
        $c = $this->leaseForm(['lease_payment_cycle' => $cycle]);

        $this->assertSame($expectedCount, $c->viewData('leaseInstallmentsPreviewCount'));
        $this->assertEquals($expectedAmount, $c->viewData('leaseInstallmentsPreviewAmount'));
    }

    public function test_a_partial_period_rounds_the_installment_count_up(): void
    {
        // 14 شهراً بدورة ربع سنوية = 4.67 → 5 أقساط، لا 4
        $c = $this->leaseForm([
            'lease_start_date'    => '2026-01-01',
            'lease_end_date'      => '2027-02-28',
            'lease_payment_cycle' => 'quarterly',
        ]);

        $this->assertSame(14, $c->viewData('leaseDurationMonths'));
        $this->assertSame(5, $c->viewData('leaseInstallmentsPreviewCount'));
    }

    public function test_the_total_is_prorated_for_a_lease_shorter_than_a_year(): void
    {
        // 6 أشهر من إيجار سنوي 120,000 = 60,000
        $c = $this->leaseForm(['lease_end_date' => '2026-06-30']);

        $this->assertSame(6, $c->viewData('leaseDurationMonths'));
        $this->assertEquals(60000.0, $c->viewData('computedLeaseTotalAmount'));
    }

    public function test_an_end_date_before_the_start_yields_zero_not_a_negative(): void
    {
        $c = $this->leaseForm(['lease_end_date' => '2025-06-30']);

        $this->assertSame(0, $c->viewData('leaseDurationMonths'));
        $this->assertEquals(0.0, $c->viewData('computedLeaseTotalAmount'));
        $this->assertSame(0, $c->viewData('leaseInstallmentsPreviewCount'));
    }

    // ───────────── التصاعد السنوي ─────────────

    public function test_escalation_compounds_on_the_previous_period_not_on_the_base(): void
    {
        // 100,000 ثم +10% ثم +10% ⇒ 110,000 ثم 121,000 (لا 120,000)
        $c = $this->leaseForm([
            'lease_end_date'    => '2028-12-31',
            'lease_annual_rent' => 100000,
        ])
            ->set('has_lease_escalation', true)
            ->set('lease_periods', [
                ['duration_months' => 12, 'increase_pct' => 0,  'annual_amount' => 0],
                ['duration_months' => 12, 'increase_pct' => 10, 'annual_amount' => 0],
                ['duration_months' => 12, 'increase_pct' => 10, 'annual_amount' => 0],
            ]);

        $periods = $c->get('lease_periods');

        $this->assertEquals(100000.0, (float) $periods[0]['annual_amount']);
        $this->assertEquals(110000.0, (float) $periods[1]['annual_amount']);
        $this->assertEquals(
            121000.0,
            (float) $periods[2]['annual_amount'],
            'التصاعد يجب أن يتراكم على الفترة السابقة لا على الأساس'
        );

        // الإجمالي = مجموع الفترات لا الإيجار × المدة
        $this->assertEquals(331000.0, $c->viewData('computedLeaseTotalAmount'));
    }

    public function test_escalation_periods_must_cover_the_whole_lease(): void
    {
        $this->leaseForm(['lease_end_date' => '2028-12-31'])
            ->set('has_lease_escalation', true)
            ->set('lease_periods', [
                ['duration_months' => 12, 'increase_pct' => 0, 'annual_amount' => 0],
            ])
            ->call('createProperty')
            ->assertHasErrors('lease_periods');

        $this->assertSame(0, Property::where('ownership_type', 'leased')->count());
    }

    public function test_a_lease_with_escalation_generates_schedules_per_period(): void
    {
        $this->leaseForm([
            'code'                => 'P-ESC',
            'lease_end_date'      => '2027-12-31',
            'lease_annual_rent'   => 100000,
            'lease_payment_cycle' => 'semi_annually',
        ])
            ->set('has_lease_escalation', true)
            ->set('lease_periods', [
                ['duration_months' => 12, 'increase_pct' => 0,  'annual_amount' => 0],
                ['duration_months' => 12, 'increase_pct' => 10, 'annual_amount' => 0],
            ])
            ->call('createProperty')
            ->assertHasNoErrors();

        $lease = Property::where('code', 'P-ESC')->firstOrFail()->activeLease;

        $this->assertEquals(210000.0, round((float) $lease->total_amount, 2));
        $this->assertCount(2, $lease->periods);
        $this->assertCount(4, $lease->schedules, 'سنتان × نصف سنوي = 4 أقساط');

        // كل فترة تُقسَّم على نفسها: 100,000 → قسطان بـ 50,000، ثم
        // 110,000 → قسطان بـ 55,000
        $amounts = $lease->schedules->sortBy('installment_no')->pluck('amount')->map(fn ($a) => (float) $a)->all();
        $this->assertEquals([50000.0, 50000.0, 55000.0, 55000.0], $amounts);
        $this->assertEquals(210000.0, round(array_sum($amounts), 2));
    }

    public function test_escalation_schedules_carry_vat_inside_the_installment(): void
    {
        $this->leaseForm([
            'code'                => 'P-ESC-VAT',
            'lease_end_date'      => '2026-12-31',
            'lease_annual_rent'   => 100000,
            'lease_payment_cycle' => 'semi_annually',
            'lease_vat_rate'      => 15,
        ])
            ->set('has_lease_escalation', true)
            ->set('lease_periods', [
                ['duration_months' => 12, 'increase_pct' => 0, 'annual_amount' => 0],
            ])
            ->call('createProperty')
            ->assertHasNoErrors();

        $lease = Property::where('code', 'P-ESC-VAT')->firstOrFail()->activeLease;

        $this->assertEquals(100000.0, round((float) $lease->total_amount, 2));
        $this->assertEquals(15000.0, round((float) $lease->vat_amount, 2));
        $this->assertEquals(115000.0, round((float) $lease->total_with_vat, 2));

        // الأقساط شاملة الضريبة ليطابق مجموعها الإجمالي بالضريبة
        $this->assertEquals(
            115000.0,
            round((float) $lease->schedules->sum('amount'), 2),
            'مجموع الأقساط يجب أن يساوي الإجمالي شامل الضريبة'
        );
    }

    // ───────────── الجدول اليدوي ─────────────

    public function test_manual_schedules_must_sum_to_the_contract_total(): void
    {
        $this->leaseForm(['lease_annual_rent' => 120000])
            ->set('lease_schedule_mode', 'manual')
            ->set('lease_manual_schedules', [
                ['due_date' => '2026-01-01', 'amount' => 50000],
                ['due_date' => '2026-07-01', 'amount' => 50000],   // 100,000 ≠ 120,000
            ])
            ->call('createProperty')
            ->assertHasErrors('lease_manual_schedules');

        $this->assertSame(0, Property::where('ownership_type', 'leased')->count());
    }

    public function test_manual_schedules_need_a_date_and_a_positive_amount_each(): void
    {
        $this->leaseForm()
            ->set('lease_schedule_mode', 'manual')
            ->set('lease_manual_schedules', [
                ['due_date' => '2026-01-01', 'amount' => 120000],
                ['due_date' => '',           'amount' => 0],
            ])
            ->call('createProperty')
            ->assertHasErrors('lease_manual_schedules');
    }

    public function test_a_balanced_manual_schedule_is_stored_exactly_as_entered(): void
    {
        $this->leaseForm([
            'code'              => 'P-MAN',
            'lease_annual_rent' => 120000,
        ])
            ->set('lease_schedule_mode', 'manual')
            ->set('lease_manual_schedules', [
                ['due_date' => '2026-02-15', 'amount' => 70000],
                ['due_date' => '2026-09-20', 'amount' => 50000],
            ])
            ->call('createProperty')
            ->assertHasNoErrors();

        $lease = Property::where('code', 'P-MAN')->firstOrFail()->activeLease;

        $this->assertSame(2, (int) $lease->installments_count);

        $rows = $lease->schedules->sortBy('installment_no')
            ->map(fn ($s) => [$s->due_date->format('Y-m-d'), (float) $s->amount])
            ->values()->all();

        $this->assertSame([
            ['2026-02-15', 70000.0],
            ['2026-09-20', 50000.0],
        ], $rows, 'الجدول اليدوي يجب أن يُخزَّن كما أُدخل، بلا توزيع تلقائي');
    }

    public function test_a_manual_schedule_must_match_the_total_including_vat(): void
    {
        // 120,000 + 15% = 138,000 — لا 120,000
        $this->leaseForm(['lease_vat_rate' => 15])
            ->set('lease_schedule_mode', 'manual')
            ->set('lease_manual_schedules', [
                ['due_date' => '2026-01-01', 'amount' => 120000],
            ])
            ->call('createProperty')
            ->assertHasErrors('lease_manual_schedules');

        $this->leaseForm(['code' => 'P-MAN-VAT', 'lease_vat_rate' => 15])
            ->set('lease_schedule_mode', 'manual')
            ->set('lease_manual_schedules', [
                ['due_date' => '2026-01-01', 'amount' => 138000],
            ])
            ->call('createProperty')
            ->assertHasNoErrors();
    }

    // ───────────── التوزيع والتقريب ─────────────

    public function test_rounding_remainder_lands_on_the_last_installment(): void
    {
        // 100,000 ÷ 3 = 33,333.33 ... والباقي يجب أن يُحمَّل الأخير
        // كي يساوي المجموع الإجمالي بالهللة
        $this->leaseForm([
            'code'                => 'P-ROUND',
            'lease_start_date'    => '2026-01-01',
            'lease_end_date'      => '2026-12-31',
            'lease_annual_rent'   => 100000,
            'lease_payment_cycle' => 'quarterly',
        ])
            ->set('lease_periods', [['duration_months' => 12, 'increase_pct' => 0, 'annual_amount' => 0]])
            ->call('createProperty')
            ->assertHasNoErrors();

        $lease = Property::where('code', 'P-ROUND')->firstOrFail()->activeLease;

        $this->assertEquals(
            100000.0,
            round((float) $lease->schedules->sum('amount'), 2),
            'مجموع الأقساط يجب أن يساوي الإجمالي بالهللة'
        );
    }

    public function test_schedules_are_not_regenerated_once_a_payment_exists(): void
    {
        $this->leaseForm([
            'code'              => 'P-PAID',
            'lease_annual_rent' => 120000,
        ])->call('createProperty')->assertHasNoErrors();

        $property = Property::where('code', 'P-PAID')->firstOrFail();
        $lease    = $property->activeLease;

        $first = $lease->schedules()->orderBy('installment_no')->first();
        $first->update(['paid_amount' => 5000, 'remaining_amount' => 5000, 'status' => 'partial']);

        $idsBefore = $lease->schedules()->orderBy('installment_no')->pluck('id')->all();

        // تعديل يغيّر الإيجار: الجدولة لا تُمحى لأن فيها دفعة مسجّلة
        Livewire::test(PropertyIndex::class)
            ->call('openEditModal', $property->id)
            ->set('form.lease_annual_rent', 240000)
            ->call('updateProperty')
            ->assertHasNoErrors();

        $this->assertSame(
            $idsBefore,
            $lease->fresh()->schedules()->orderBy('installment_no')->pluck('id')->all(),
            'حُذفت جدولة فيها دفعة مسجّلة — هذا يمحو سجلاً مالياً'
        );
        $this->assertEquals(5000.0, (float) $first->fresh()->paid_amount);
    }
}
