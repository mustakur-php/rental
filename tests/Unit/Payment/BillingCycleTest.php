<?php

namespace Tests\Unit\Payment;

use App\Domains\Payment\Services\BillingCycle;
use App\Domains\Property\Services\LeaseCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * دورة السداد هي نقطة التقاء عقد المستأجر وعقد المالك، وكان حسابها
 * منسوخاً في موضعين مستقلّين. النسختان كانتا متطابقتين حرفياً — وهذا
 * بالضبط ما يجعل التباعد خطيراً: تصحيح في واحدة يترك الأخرى تحسب
 * عدداً مختلفاً للأقساط على العقد نفسه، بلا أي إشارة إلا أرقام لا
 * تتوازن.
 *
 * هذه الاختبارات تحرس المصدر الموحَّد، وتثبّت أن المسارين ما زالا
 * يتفقان.
 */
class BillingCycleTest extends TestCase
{
    public static function cycleNames(): array
    {
        return [
            'monthly'       => ['monthly', 1],
            'two_months'    => ['two_months', 2],
            'bimonthly'     => ['bimonthly', 2],
            'quarterly'     => ['quarterly', 3],
            'semi_annually' => ['semi_annually', 6],
            'semi_annual'   => ['semi_annual', 6],
            'annually'      => ['annually', 12],
            'annual'        => ['annual', 12],
        ];
    }

    #[DataProvider('cycleNames')]
    public function test_each_stored_cycle_name_resolves_to_its_months(string $cycle, int $months): void
    {
        // كل اسم من هذه موجود في بيانات قائمة. حذف أحدها يُسقطه إلى
        // default = شهري، فيتضاعف عدد الأقساط على عقد نصف سنوي بستة
        // أضعاف بصمت.
        $this->assertSame($months, BillingCycle::months($cycle));
    }

    public function test_an_unknown_cycle_falls_back_to_monthly(): void
    {
        $this->assertSame(1, BillingCycle::months('every_blue_moon'));
    }

    #[DataProvider('cycleNames')]
    public function test_the_lease_path_and_the_cycle_source_agree(string $cycle, int $months): void
    {
        // LeaseCalculator يُفوّض الآن إلى BillingCycle. لو عاد أحدهما
        // إلى نسخته الخاصة سقط هذا.
        $this->assertSame(
            BillingCycle::months($cycle),
            LeaseCalculator::cycleMonths($cycle),
            "مسار عقود الملاك يحسب دورة {$cycle} بشكل مختلف"
        );

        $this->assertSame(
            BillingCycle::installmentsBetween('2026-01-01', '2027-06-30', $cycle),
            LeaseCalculator::installmentsBetween('2026-01-01', '2027-06-30', $cycle),
            "مسار عقود الملاك يحسب عدد أقساط دورة {$cycle} بشكل مختلف"
        );
    }

    public function test_an_inclusive_end_date_makes_a_whole_year(): void
    {
        $this->assertSame(12, BillingCycle::installmentsBetween('2026-01-01', '2026-12-31', 'monthly'));
        $this->assertSame(1, BillingCycle::installmentsBetween('2026-01-01', '2026-12-31', 'annually'));
    }

    public function test_a_partial_cycle_rounds_up(): void
    {
        // 14 شهراً ÷ 3 = 4.67 ⇒ 5 أقساط
        $this->assertSame(5, BillingCycle::installmentsBetween('2026-01-01', '2027-02-28', 'quarterly'));
    }

    public function test_a_thirty_five_month_annual_contract_gets_three_payments(): void
    {
        // الأشهر 1 و13 و25 — floor يُنتج دفعتين وهو خطأ
        $this->assertSame(3, BillingCycle::installmentsBetween('2026-01-01', '2028-11-30', 'annually'));
    }

    public function test_an_end_of_month_start_does_not_gain_a_phantom_installment(): void
    {
        // 31 مايو ← 30 مايو: سنة واحدة بالضبط، 12 قسطاً لا 13.
        // المقارنة بالأشهر الميلادية تتجنّب انضغاط الأيام الذي يُحدثه
        // addMonthsNoOverflow (31 مايو ← 30 يونيو ← ... ← 28 مايو).
        $this->assertSame(12, BillingCycle::installmentsBetween('2026-05-31', '2027-05-30', 'monthly'));
    }

    public function test_a_single_day_still_yields_one_installment(): void
    {
        $this->assertSame(1, BillingCycle::installmentsBetween('2026-01-01', '2026-01-01', 'annually'));
    }
}
