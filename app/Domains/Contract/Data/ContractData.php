<?php

namespace App\Domains\Contract\Data;

/**
 * شروط عقد المستأجر، مجموعةً من نموذج الواجهة.
 *
 * ejarNumber و contractFilePath أُضيفا لاحقاً: كانا يُكتبان من
 * الكومبوننت بـ update() بعد أن يُغلق الـ Action معاملته، فلم يكن
 * لعقد المستأجر تمثيلٌ كامل مستقلّ عن الشاشة، وكان على كل مُنادٍ
 * للـ Action أن يتذكّر كتابةً ثانية لا يذكرها شيء في توقيعه.
 */
class ContractData
{
    public function __construct(
        public int $tenantId,
        public int $unitId,
        public string $startDate,
        public string $endDate,
        public string $billingCycle,
        public float $totalAmount,
        public float $vatRate = 15,
        public ?string $notes = null,
        public float $depositAmount = 0,
        public array $periods = [],           // [{duration_months, annual_amount, increase_percentage}]
        public array $manualSchedules = [],   // [{due_date, amount}] — المبلغ شامل الضريبة
        public ?string $ejarNumber = null,
        public ?string $contractFilePath = null,
    ) {
    }
}
