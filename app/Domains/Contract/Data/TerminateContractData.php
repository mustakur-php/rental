<?php

namespace App\Domains\Contract\Data;

/**
 * شروط إنهاء عقد المستأجر.
 *
 * تقابل ContractData: نفس المفهوم للعملية المعاكسة. كانت هذه الشروط
 * تُقرأ من مصفوفة terminateForm في كومبوننت ContractIndex مباشرةً،
 * فلم يكن للإنهاء — وهو تغيير حالة مالية على ثلاثة جداول — تمثيلٌ
 * مستقلّ عن الشاشة التي أدخلته.
 */
final class TerminateContractData
{
    public function __construct(
        public string $date,
        public string $reason,
        public ?string $notes = null,
    ) {
    }

    /** يبنيها من مصفوفة نموذج ContractIndex */
    public static function fromForm(array $form): self
    {
        return new self(
            date:   (string) ($form['date'] ?? ''),
            reason: (string) ($form['reason'] ?? ''),
            notes:  ($form['notes'] ?? '') ?: null,
        );
    }
}
