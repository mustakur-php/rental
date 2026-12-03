<?php

namespace App\Domains\Property\Services;

use App\Domains\Payment\Services\BillingCycle;
use Carbon\Carbon;
use DateTimeInterface;

/**
 * حساب عقد المالك: المدة، الإجمالي، الضريبة، عدد الأقساط، والتصاعد.
 *
 * كان هذا الحساب داخل PropertyIndex، أي داخل كومبوننت واجهة: لا يمكن
 * استدعاؤه إلا ببناء الكومبوننت كاملاً، ولا إعادة استخدامه في تقرير
 * أو أمر سطري، ولا اختبار رقم منه وحده. وهو أكثر ما يستحق ذلك في
 * النظام: أرقامه تذهب إلى العقود والإقرارات.
 *
 * الكلاس نقيّ: لا قاعدة بيانات ولا حالة واجهة. يدخل شروط العقد ويخرج
 * أرقام. الكتابة في قاعدة البيانات مسؤولية غيره.
 */
final class LeaseCalculator
{
    /**
     * @param array<int, array{duration_months: int|string, increase_pct?: int|float|string, annual_amount?: int|float|string}> $periods
     *        فترات التصاعد؛ مصفوفة فارغة تعني عقداً بإيجار ثابت.
     */
    public function __construct(
        private readonly ?string $startDate,
        private readonly ?string $endDate,
        private readonly float $annualRent = 0.0,
        private readonly string $cycle = 'monthly',
        private readonly float $vatRate = 0.0,
        private readonly array $periods = [],
    ) {
    }

    /** يبني الحاسبة من مصفوفة نموذج PropertyIndex */
    public static function fromForm(array $form, bool $hasEscalation = false, array $periods = []): self
    {
        return new self(
            startDate:  $form['lease_start_date'] ?? null,
            endDate:    $form['lease_end_date'] ?? null,
            annualRent: (float) ($form['lease_annual_rent'] ?? 0),
            cycle:      $form['lease_payment_cycle'] ?? 'monthly',
            vatRate:    (float) ($form['lease_vat_rate'] ?? 0),
            periods:    $hasEscalation ? $periods : [],
        );
    }

    /**
     * حساب الدورة مشترك مع عقود المستأجرين، فمصدره واحد: BillingCycle.
     * هذان الغلافان يُبقيان الواجهة هنا مريحة بلا نسخة ثانية من المنطق.
     */
    public static function cycleMonths(string $cycle): int
    {
        return BillingCycle::months($cycle);
    }

    /** عدد الأقساط بين تاريخين، مُقرَّباً للأعلى: 14 شهراً ربع سنوي = 5 */
    public static function installmentsBetween(
        string|DateTimeInterface $startDate,
        string|DateTimeInterface $endDate,
        string $cycle
    ): int {
        return BillingCycle::installmentsBetween($startDate, $endDate, $cycle);
    }

    /** الإيجار السنوي محسوباً رجوعاً من إجمالي مخزون (يُستخدم عند التعديل) */
    public static function annualRentFromTotal(
        float $totalAmount,
        string|DateTimeInterface $startDate,
        string|DateTimeInterface $endDate
    ): float {
        if ($totalAmount <= 0) {
            return 0.0;
        }

        $months = (int) Carbon::parse($startDate)
            ->diffInMonths(Carbon::parse($endDate)->addDay());

        return $months ? round($totalAmount * 12 / $months, 2) : $totalAmount;
    }

    public function durationMonths(): int
    {
        if (! $this->startDate || ! $this->endDate) {
            return 0;
        }

        $start = Carbon::parse($this->startDate)->startOfDay();
        $end   = Carbon::parse($this->endDate)->startOfDay();

        if ($end->lte($start)) {
            return 0;
        }

        return (int) $start->diffInMonths($end->copy()->addDay());
    }

    /**
     * مبالغ الفترات بعد تطبيق التصاعد.
     *
     * النسبة تتراكم على الفترة السابقة لا على الأساس: 100,000 ثم +10%
     * مرتين تُنتج 110,000 ثم 121,000، لا 120,000.
     */
    public function escalatedPeriods(): array
    {
        $periods = $this->periods;

        foreach ($periods as $i => &$period) {
            $period['annual_amount'] = $i === 0
                ? $this->annualRent
                : round(
                    (float) $periods[$i - 1]['annual_amount']
                        * (1 + (float) ($period['increase_pct'] ?? 0) / 100),
                    2
                );
        }
        unset($period);

        return $periods;
    }

    public function totalAmount(): float
    {
        if ($this->periods !== []) {
            $total = 0.0;
            foreach ($this->escalatedPeriods() as $period) {
                $total += (float) ($period['annual_amount'] ?? 0)
                    * ((int) ($period['duration_months'] ?? 0) / 12);
            }

            return round($total, 2);
        }

        $months = $this->durationMonths();

        if (! $this->annualRent || ! $months) {
            return 0.0;
        }

        return round($this->annualRent * ($months / 12), 2);
    }

    /** الضريبة تُضاف فوق الإيجار ولا تُستخرج منه */
    public function vatAmount(): float
    {
        return round($this->totalAmount() * $this->vatRate / 100, 2);
    }

    public function totalWithVat(): float
    {
        return round($this->totalAmount() + $this->vatAmount(), 2);
    }

    public function installmentsCount(): int
    {
        $step = self::cycleMonths($this->cycle);

        if ($this->periods !== []) {
            $count = 0;
            foreach ($this->periods as $period) {
                $count += max(1, (int) ceil(((int) ($period['duration_months'] ?? 0)) / $step));
            }

            return $count;
        }

        $months = $this->durationMonths();

        return $months ? max(1, (int) ceil($months / $step)) : 0;
    }

    /** قيمة القسط المعروضة — من الإجمالي شامل الضريبة ليطابق المولَّد فعلاً */
    public function installmentAmount(): float
    {
        $total = $this->totalWithVat() ?: $this->totalAmount();
        $count = $this->installmentsCount();

        return ($count && $total) ? round($total / $count, 2) : 0.0;
    }
}
