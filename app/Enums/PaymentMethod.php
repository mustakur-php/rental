<?php

namespace App\Enums;

/**
 * طرق الدفع المعتمدة (FIN-09).
 *
 * كانت المفردة مفتوحة: قاعدة التحقق `['required','string']` تقبل أي نصّ،
 * وثلاث شاشات تعرض أربع خيارات بأسماء متباينة («تحويل بنكي» في شاشة،
 * «حوالة بنكية» في أخرى)، والفعل المالي يكتب ما يُسلَّم له بلا فحص.
 * فصار العمود `method` يحمل مفردةً لم يعتمدها أحد، وتقريرُ تحليلٍ
 * بحسب طريقة الدفع يتفرّع على قيمٍ لا معنى لها.
 *
 * قرار المستخدم: المعتمد اثنان — حوالة بنكية ونقداً.
 *
 * ‼ هذا النوع ليس cast على `Payment::method` ولا على
 * `PropertyLeaseSchedule::payment_method`، وذلك متعمَّد: البيانات
 * القائمة تحمل `cheque` و`online` و`other`، وأي cast يجعل مجرّد قراءة
 * صفٍّ قديم يرمي ValueError — فتسقط الشاشة بدل أن تعرض الصفّ. فالحصر
 * يقع على الكتابة الجديدة وحدها، والعرض يبقى متسامحاً مع ما كُتب قبله.
 */
enum PaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cash         = 'cash';

    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => 'حوالة بنكية',
            self::Cash         => 'نقداً',
        };
    }

    /** @return array<int,string> القيم المعتمدة للكتابة */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return array<string,string> القيمة ⇦ التسمية، لقوائم الاختيار */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    /**
     * مفردةٌ كانت مقبولة ثم لم تُعتمد. تبقى معروضة لأن الصفّ القديم حقيقة
     * مالية مسجَّلة لا خطأ إدخال، لكنها مسمّاة بما يمنع قراءتها خياراً قائماً.
     */
    private const RETIRED = [
        'cheque' => 'شيك',
        'online' => 'دفع إلكتروني',
        'other'  => 'أخرى',
    ];

    /**
     * تسمية أي قيمة مخزَّنة — معتمدةً كانت أو قديمة أو مجهولة.
     *
     * لا ترمي أبداً: الدالة تُستدعى من الشاشات والتصديرات على صفوفٍ
     * كُتبت قبل الحصر، وسقوط الشاشة على قيمةٍ قديمة أسوأ من عرضها.
     */
    public static function describe(?string $value): string
    {
        if (blank($value)) {
            return '—';
        }

        if ($case = self::tryFrom($value)) {
            return $case->label();
        }

        if ($retired = self::RETIRED[$value] ?? null) {
            return $retired.' (طريقة غير معتمدة)';
        }

        // قيمةٌ لا نعرفها أصلاً: نعرضها كما هي ومعها ما يقوله ذلك.
        return $value.' (طريقة غير معتمدة)';
    }
}
