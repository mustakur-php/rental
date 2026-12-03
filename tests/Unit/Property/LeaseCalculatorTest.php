<?php

namespace Tests\Unit\Property;

use App\Domains\Property\Services\LeaseCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * اختبارات نقيّة للحساب المالي: لا قاعدة بيانات ولا كومبوننت ولا جلسة.
 *
 * هذا هو مكسب إخراج الحساب من PropertyIndex. الحالات أدناه كانت غير
 * عملية من خلال الكومبوننت — تحتاج إنشاء شركة وعقار وتسجيل دخول
 * لاختبار قسمة — فلم تُختبر، وهي بالضبط حيث تسكن أخطاء الكسور.
 */
class LeaseCalculatorTest extends TestCase
{
    public static function cycles(): array
    {
        return [
            'شهري'      => ['monthly', 1],
            'شهرين'     => ['two_months', 2],
            'bimonthly' => ['bimonthly', 2],
            'ربع سنوي'  => ['quarterly', 3],
            'نصف سنوي'  => ['semi_annually', 6],
            'semi_annual' => ['semi_annual', 6],
            'سنوي'      => ['annually', 12],
            'annual'    => ['annual', 12],
            'مجهول'     => ['whatever', 1],
        ];
    }

    #[DataProvider('cycles')]
    public function test_every_cycle_name_maps_to_its_month_count(string $cycle, int $months): void
    {
        // الأسماء المزدوجة موجودة في بيانات قائمة: حذف أحدها يحوّل
        // عقداً نصف سنوي إلى شهري بصمت عبر default
        $this->assertSame($months, LeaseCalculator::cycleMonths($cycle));
    }

    public function test_an_inclusive_end_date_counts_as_a_full_year(): void
    {
        // 2026-01-01 → 2026-12-31 سنة كاملة، لا 11 شهراً
        $calc = new LeaseCalculator('2026-01-01', '2026-12-31', 120000, 'monthly');

        $this->assertSame(12, $calc->durationMonths());
        $this->assertSame(12, $calc->installmentsCount());
    }

    public function test_a_leap_day_end_date_still_counts_whole_months(): void
    {
        $calc = new LeaseCalculator('2028-01-01', '2028-02-29', 120000, 'monthly');

        $this->assertSame(2, $calc->durationMonths());
    }

    public function test_missing_dates_yield_zero_rather_than_an_error(): void
    {
        $this->assertSame(0, (new LeaseCalculator(null, null, 120000))->durationMonths());
        $this->assertSame(0, (new LeaseCalculator('2026-01-01', null, 120000))->durationMonths());
        $this->assertSame(0.0, (new LeaseCalculator(null, null, 120000))->totalAmount());
    }

    public function test_an_end_date_equal_to_the_start_is_zero_months(): void
    {
        $calc = new LeaseCalculator('2026-01-01', '2026-01-01', 120000);

        $this->assertSame(0, $calc->durationMonths());
        $this->assertSame(0.0, $calc->totalAmount());
        $this->assertSame(0, $calc->installmentsCount());
        $this->assertSame(0.0, $calc->installmentAmount());
    }

    public function test_the_total_is_prorated_by_months_not_by_whole_years(): void
    {
        // 18 شهراً من إيجار سنوي 100,000 = 150,000
        $calc = new LeaseCalculator('2026-01-01', '2027-06-30', 100000, 'monthly');

        $this->assertSame(18, $calc->durationMonths());
        $this->assertSame(150000.0, $calc->totalAmount());
    }

    public function test_vat_sits_on_top_of_the_rent(): void
    {
        $calc = new LeaseCalculator('2026-01-01', '2026-12-31', 100000, 'monthly', 15);

        $this->assertSame(100000.0, $calc->totalAmount());
        $this->assertSame(15000.0, $calc->vatAmount());
        $this->assertSame(115000.0, $calc->totalWithVat());
    }

    public function test_a_zero_vat_rate_leaves_the_total_untouched(): void
    {
        $calc = new LeaseCalculator('2026-01-01', '2026-12-31', 100000, 'monthly', 0);

        $this->assertSame(0.0, $calc->vatAmount());
        $this->assertSame(100000.0, $calc->totalWithVat());
    }

    public function test_vat_is_rounded_to_halalas(): void
    {
        // 33,333.33 × 15% = 4,999.9995 → 5,000.00
        $calc = new LeaseCalculator('2026-01-01', '2026-12-31', 33333.33, 'monthly', 15);

        $this->assertSame(33333.33, $calc->totalAmount());
        $this->assertSame(5000.0, $calc->vatAmount());
        $this->assertSame(38333.33, $calc->totalWithVat());
    }

    // ───────────── التصاعد ─────────────

    public function test_escalation_compounds_rather_than_adding_to_the_base(): void
    {
        $calc = new LeaseCalculator('2026-01-01', '2028-12-31', 100000, 'annually', 0, [
            ['duration_months' => 12, 'increase_pct' => 0],
            ['duration_months' => 12, 'increase_pct' => 10],
            ['duration_months' => 12, 'increase_pct' => 10],
        ]);

        $amounts = array_column($calc->escalatedPeriods(), 'annual_amount');

        $this->assertSame([100000.0, 110000.0, 121000.0], array_map('floatval', $amounts));
        $this->assertSame(331000.0, $calc->totalAmount());
    }

    public function test_a_negative_escalation_reduces_the_rent(): void
    {
        // تخفيض متفاوَض عليه: -10% على الفترة الثانية
        $calc = new LeaseCalculator('2026-01-01', '2027-12-31', 100000, 'annually', 0, [
            ['duration_months' => 12, 'increase_pct' => 0],
            ['duration_months' => 12, 'increase_pct' => -10],
        ]);

        $amounts = array_map('floatval', array_column($calc->escalatedPeriods(), 'annual_amount'));

        $this->assertSame([100000.0, 90000.0], $amounts);
        $this->assertSame(190000.0, $calc->totalAmount());
    }

    public function test_a_period_shorter_than_a_year_is_prorated(): void
    {
        // 6 أشهر بإيجار سنوي 100,000 = 50,000
        $calc = new LeaseCalculator('2026-01-01', '2026-06-30', 100000, 'quarterly', 0, [
            ['duration_months' => 6, 'increase_pct' => 0],
        ]);

        $this->assertSame(50000.0, $calc->totalAmount());
        $this->assertSame(2, $calc->installmentsCount());
    }

    public function test_a_period_shorter_than_one_cycle_still_gets_one_installment(): void
    {
        // فترة شهرين بدورة ربع سنوية: 2÷3 = 0.67 → قسط واحد لا صفر
        $calc = new LeaseCalculator('2026-01-01', '2026-02-28', 120000, 'quarterly', 0, [
            ['duration_months' => 2, 'increase_pct' => 0],
        ]);

        $this->assertSame(1, $calc->installmentsCount());
    }

    public function test_escalation_overrides_the_plain_rent_times_duration_total(): void
    {
        // مدة العقد 36 شهراً لكن الفترات تحدّد الإجمالي، لا الإيجار × المدة
        $calc = new LeaseCalculator('2026-01-01', '2028-12-31', 100000, 'annually', 0, [
            ['duration_months' => 24, 'increase_pct' => 0],
            ['duration_months' => 12, 'increase_pct' => 50],
        ]);

        // 100,000×2 + 150,000×1 = 350,000 (وليس 300,000)
        $this->assertSame(350000.0, $calc->totalAmount());
    }

    // ───────────── عدد الأقساط بين تاريخين ─────────────

    public function test_installments_between_rounds_partial_cycles_up(): void
    {
        // 14 شهراً ÷ 3 = 4.67 → 5
        $this->assertSame(5, LeaseCalculator::installmentsBetween('2026-01-01', '2027-02-28', 'quarterly'));
        // 12 ÷ 3 = 4 بالضبط
        $this->assertSame(4, LeaseCalculator::installmentsBetween('2026-01-01', '2026-12-31', 'quarterly'));
    }

    public function test_installments_between_never_returns_zero(): void
    {
        // يوم واحد: لا يصحّ أن يكون العقد بلا قسط
        $this->assertSame(1, LeaseCalculator::installmentsBetween('2026-01-01', '2026-01-01', 'annually'));
    }

    // ───────────── الحساب الرجوعي ─────────────

    public function test_annual_rent_is_recovered_from_a_stored_total(): void
    {
        // 150,000 على 18 شهراً ⇒ 100,000 سنوياً
        $this->assertSame(
            100000.0,
            LeaseCalculator::annualRentFromTotal(150000, '2026-01-01', '2027-06-30')
        );
    }

    public function test_a_zero_total_recovers_as_zero_not_as_a_division_error(): void
    {
        $this->assertSame(0.0, LeaseCalculator::annualRentFromTotal(0, '2026-01-01', '2026-12-31'));
    }

    public function test_a_same_day_lease_returns_the_total_itself(): void
    {
        // صفر شهر: لا قسمة على صفر
        $this->assertSame(
            50000.0,
            LeaseCalculator::annualRentFromTotal(50000, '2026-01-01', '2025-12-31')
        );
    }

    // ───────────── البناء من النموذج ─────────────

    public function test_building_from_a_form_ignores_periods_when_escalation_is_off(): void
    {
        $form = [
            'lease_start_date'    => '2026-01-01',
            'lease_end_date'      => '2027-12-31',
            'lease_annual_rent'   => 100000,
            'lease_payment_cycle' => 'annually',
            'lease_vat_rate'      => 0,
        ];

        $withPeriods = LeaseCalculator::fromForm($form, false, [
            ['duration_months' => 12, 'increase_pct' => 500],
        ]);

        // التصاعد مُطفأ ⇒ 100,000 × سنتين، والفترات مُهملة تماماً
        $this->assertSame(200000.0, $withPeriods->totalAmount());
    }

    public function test_building_from_an_empty_form_is_safe(): void
    {
        $calc = LeaseCalculator::fromForm([]);

        $this->assertSame(0, $calc->durationMonths());
        $this->assertSame(0.0, $calc->totalAmount());
        $this->assertSame(0.0, $calc->installmentAmount());
    }
}
