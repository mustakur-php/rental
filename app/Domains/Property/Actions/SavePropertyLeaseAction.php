<?php

namespace App\Domains\Property\Actions;

use App\Domains\Property\Data\PropertyLeaseData;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeasePeriod;
use App\Domains\Property\Services\LeaseCalculator;
use App\Domains\Property\Services\LeaseScheduleGenerator;

/**
 * إنشاء عقد مالك العقار أو تحديثه، مع فترات التصاعد وجدولة الأقساط.
 *
 * عقد المستأجر كان له CreateContractAction، وعقد المالك كان يُنشأ
 * داخل كومبوننت PropertyIndex: نفس المفهوم بمعماريتين، وهو جوهر
 * ملاحظة ARC-06. والأسوأ أن مسار الإنشاء ومسار التعديل كانا نسختين
 * منفصلتين داخل الكومبوننت نفسه، تُجمّعان الحقول المالية (الإجمالي،
 * نسبة الضريبة، مبلغها، الإجمالي بها) كلٌّ على حدة.
 *
 * هنا مسار واحد: يُحدِّث العقد النشط إن وُجد، ويُنشئ غيره.
 */
final class SavePropertyLeaseAction
{
    public function __construct(
        private readonly LeaseScheduleGenerator $generator,
    ) {
    }

    public function execute(Property $property, PropertyLeaseData $data): PropertyLease
    {
        $calculator = new LeaseCalculator(
            startDate:  $data->startDate,
            endDate:    $data->endDate,
            annualRent: $data->annualRent,
            cycle:      $data->paymentCycle,
            vatRate:    $data->vatRate,
            periods:    $data->periods,
        );

        $totalAmount = $calculator->totalAmount();

        $attributes = [
            'owner_name'            => $data->ownerName,
            'owner_mobile'          => $data->ownerMobile,
            'owner_iban'            => $data->ownerIban,
            'lease_contract_number' => $data->contractNumber,
            'start_date'            => $data->startDate,
            'end_date'              => $data->endDate,
            'total_amount'          => $totalAmount,
            'vat_rate'              => $data->vatRate,
            'vat_amount'            => $calculator->vatAmount(),
            'total_with_vat'        => $calculator->totalWithVat(),
            'payment_cycle'         => $data->paymentCycle,
        ];

        $lease = $property->activeLease;

        if ($lease) {
            // الحالة لا تُمَسّ عند التعديل: عقدٌ أُنهي لا يعود نشطاً بتعديل بياناته
            $lease->update($attributes);
        } else {
            $lease = PropertyLease::create($attributes + [
                'property_id'        => $property->id,
                'installments_count' => $calculator->installmentsCount(),
                'status'             => 'active',
            ]);
        }

        $this->syncPeriods($lease, $calculator, $data);

        // عدد الأقساط يُضبط من المولِّد بعد أن يعرف ما كتبه فعلاً
        $data->isManual()
            ? $this->generator->generateManual($lease, $data->manualSchedules)
            : $this->generator->generateAuto($lease);

        return $lease->fresh();
    }

    private function syncPeriods(
        PropertyLease $lease,
        LeaseCalculator $calculator,
        PropertyLeaseData $data
    ): void {
        $lease->periods()->delete();

        if (! $data->hasEscalation()) {
            return;
        }

        foreach ($calculator->escalatedPeriods() as $i => $period) {
            PropertyLeasePeriod::create([
                'property_lease_id'   => $lease->id,
                'period_no'           => $i + 1,
                'duration_months'     => (int) $period['duration_months'],
                'annual_amount'       => (float) $period['annual_amount'],
                'increase_percentage' => (float) ($period['increase_pct'] ?? 0),
            ]);
        }
    }
}
