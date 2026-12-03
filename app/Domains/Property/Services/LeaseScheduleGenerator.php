<?php

namespace App\Domains\Property\Services;

use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use Carbon\Carbon;

/**
 * توليد جدولة أقساط عقد المالك.
 *
 * أدقّ ما في النظام وأخطره: يمحو الجدولة ويكتبها من جديد. كان داخل
 * PropertyIndex، فحمايته الوحيدة (الامتناع إن سُجّلت دفعة) مدفونةً في
 * كومبوننت واجهة بلا اختبار مباشر.
 *
 * الأقساط تُولَّد شاملةً الضريبة ليساوي مجموعها الإجمالي بالضريبة،
 * وباقي التقريب يُحمَّل القسط الأخير كي تتوازن الهللات.
 */
final class LeaseScheduleGenerator
{
    /**
     * هل سُجّلت دفعة على أي قسط؟
     *
     * إن نعم فالجدولة سجلّ مالي لا مسوَّدة: محوها يمحو ما حدث فعلاً.
     */
    public function hasRecordedPayments(PropertyLease $lease): bool
    {
        return $lease->schedules()
            ->where(fn ($q) => $q->where('paid_amount', '>', 0)
                ->orWhereIn('status', ['paid', 'partial']))
            ->exists();
    }

    /**
     * جدولة يدوية: تُخزَّن كما أُدخلت بلا توزيع تلقائي.
     *
     * @param array<int, array{due_date: string, amount: float|int|string}> $rows
     * @return int|null عدد الأقساط المولّدة، أو null إن امتنع التوليد
     */
    public function generateManual(PropertyLease $lease, array $rows): ?int
    {
        if ($this->hasRecordedPayments($lease)) {
            return null;
        }

        $lease->schedules()->delete();

        foreach (array_values($rows) as $i => $row) {
            $amount = round((float) $row['amount'], 2);

            PropertyLeaseSchedule::create([
                'property_lease_id' => $lease->id,
                'installment_no'    => $i + 1,
                'due_date'          => $row['due_date'],
                'amount'            => $amount,
                'paid_amount'       => 0,
                'remaining_amount'  => $amount,
                'status'            => 'pending',
            ]);
        }

        $count = count($rows);
        $lease->update(['installments_count' => $count]);

        return $count;
    }

    /**
     * جدولة تلقائية: بفترات التصاعد إن وُجدت، وإلا بالتقسيم المتساوي.
     *
     * @return int|null عدد الأقساط المولّدة، أو null إن امتنع التوليد
     */
    public function generateAuto(PropertyLease $lease): ?int
    {
        if ($this->hasRecordedPayments($lease)) {
            return null;
        }

        $lease->schedules()->delete();

        $periods = $lease->periods()->orderBy('period_no')->get();

        $count = $periods->isNotEmpty()
            ? $this->generateFromPeriods($lease, $periods)
            : $this->generateEvenly($lease);

        $lease->update(['installments_count' => $count]);

        return $count;
    }

    /** أقساط لكل فترة تصاعد على حدة، والضريبة تُضاف على مستوى الفترة */
    private function generateFromPeriods(PropertyLease $lease, $periods): int
    {
        $monthStep     = LeaseCalculator::cycleMonths($lease->payment_cycle);
        $vatMultiplier = 1 + ((float) ($lease->vat_rate ?? 0) / 100);

        $installmentNo   = 1;
        $periodStartDate = Carbon::parse($lease->start_date);

        foreach ($periods as $period) {
            $durationMonths = (int) $period->duration_months;
            $periodTotal    = round(
                (float) $period->annual_amount * ($durationMonths / 12) * $vatMultiplier,
                2
            );

            $periodInstallments = max(1, (int) floor($durationMonths / $monthStep));
            $baseAmount         = round($periodTotal / $periodInstallments, 2);

            for ($i = 1; $i <= $periodInstallments; $i++) {
                // الباقي على الأخير كي يساوي المجموع إجمالي الفترة
                $amount = $i === $periodInstallments
                    ? round($periodTotal - ($baseAmount * ($periodInstallments - 1)), 2)
                    : $baseAmount;

                $this->writeSchedule(
                    $lease,
                    $installmentNo++,
                    $periodStartDate->copy()->addMonthsNoOverflow(($i - 1) * $monthStep),
                    $amount
                );
            }

            $periodStartDate->addMonthsNoOverflow($durationMonths);
        }

        return $installmentNo - 1;
    }

    /** تقسيم متساوٍ للإجمالي شامل الضريبة على عدد الأقساط */
    private function generateEvenly(PropertyLease $lease): int
    {
        $monthStep    = LeaseCalculator::cycleMonths($lease->payment_cycle);
        $totalAmount  = round((float) ($lease->total_with_vat ?: $lease->total_amount), 2);
        $installments = LeaseCalculator::installmentsBetween(
            $lease->start_date,
            $lease->end_date,
            $lease->payment_cycle
        );

        $baseAmount = round($totalAmount / $installments, 2);
        $startDate  = Carbon::parse($lease->start_date);

        for ($i = 1; $i <= $installments; $i++) {
            $amount = $i === $installments
                ? round($totalAmount - ($baseAmount * ($installments - 1)), 2)
                : $baseAmount;

            $this->writeSchedule(
                $lease,
                $i,
                $startDate->copy()->addMonthsNoOverflow(($i - 1) * $monthStep),
                $amount
            );
        }

        return $installments;
    }

    private function writeSchedule(PropertyLease $lease, int $no, Carbon $dueDate, float $amount): void
    {
        PropertyLeaseSchedule::create([
            'property_lease_id' => $lease->id,
            'installment_no'    => $no,
            'due_date'          => $dueDate->toDateString(),
            'amount'            => $amount,
            'paid_amount'       => 0,
            'remaining_amount'  => $amount,
            'status'            => 'pending',
        ]);
    }
}
