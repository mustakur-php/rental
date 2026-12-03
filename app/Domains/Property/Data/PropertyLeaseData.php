<?php

namespace App\Domains\Property\Data;

/**
 * شروط عقد مالك العقار، مجموعةً من نموذج الواجهة.
 *
 * تقابل ContractData لعقد المستأجر: نفس المفهوم بنفس البنية. كانت
 * هذه الشروط تُقرأ مباشرةً من حالة كومبوننت PropertyIndex، فلم يكن
 * لعقد المالك تمثيلٌ مستقلّ عن الشاشة التي أدخلته.
 */
class PropertyLeaseData
{
    public function __construct(
        public string $ownerName,
        public string $startDate,
        public string $endDate,
        public float $annualRent,
        public string $paymentCycle,
        public float $vatRate = 0,
        public ?string $ownerMobile = null,
        public ?string $ownerIban = null,
        public ?string $contractNumber = null,
        /** @var array<int, array{duration_months: int|string, increase_pct?: int|float|string}> */
        public array $periods = [],
        /** @var array<int, array{due_date: string, amount: int|float|string}> المبالغ شاملة الضريبة */
        public array $manualSchedules = [],
    ) {
    }

    /** يبنيها من مصفوفة نموذج PropertyIndex */
    public static function fromForm(
        array $form,
        bool $hasEscalation = false,
        array $periods = [],
        bool $isManual = false,
        array $manualSchedules = []
    ): self {
        return new self(
            ownerName:       (string) ($form['owner_name'] ?? ''),
            startDate:       (string) ($form['lease_start_date'] ?? ''),
            endDate:         (string) ($form['lease_end_date'] ?? ''),
            annualRent:      (float) ($form['lease_annual_rent'] ?? 0),
            paymentCycle:    (string) ($form['lease_payment_cycle'] ?? 'monthly'),
            vatRate:         (float) ($form['lease_vat_rate'] ?? 0),
            ownerMobile:     $form['owner_mobile'] ?? null,
            ownerIban:       $form['owner_iban'] ?? null,
            contractNumber:  $form['lease_contract_number'] ?? null,
            periods:         $hasEscalation ? $periods : [],
            manualSchedules: $isManual ? $manualSchedules : [],
        );
    }

    public function hasEscalation(): bool
    {
        return $this->periods !== [];
    }

    public function isManual(): bool
    {
        return $this->manualSchedules !== [];
    }
}
