<?php

namespace App\Domains\Payment\Services;

use Carbon\Carbon;
use DateTimeInterface;

/**
 * دورة السداد: كم شهراً بين قسطين، وكم قسطاً بين تاريخين.
 *
 * هذا الحساب هو نقطة التقاء عقد المستأجر وعقد المالك، وكان منسوخاً في
 * موضعين مستقلّين: CreateContractAction و PropertyIndex. النسختان
 * متطابقتان حرفياً اليوم، وهذا بالضبط ما يجعل التباعد خطيراً — تصحيح
 * في واحدة يترك الأخرى تحسب عدداً مختلفاً للأقساط على العقد نفسه، ولا
 * شيء يُشير إلى ذلك إلا أرقام لا تتوازن.
 *
 * الأسماء المزدوجة (bimonthly/two_months، semi_annual/semi_annually)
 * موجودة في بيانات قائمة فلا تُحذف: السقوط إلى default يحوّل عقداً
 * نصف سنوي إلى شهري بصمت.
 */
final class BillingCycle
{
    public static function months(string $cycle): int
    {
        return match ($cycle) {
            'monthly'                      => 1,
            'two_months', 'bimonthly'      => 2,
            'quarterly'                    => 3,
            'semi_annually', 'semi_annual' => 6,
            'annually', 'annual'           => 12,
            default                        => 1,
        };
    }

    /**
     * عدد الأقساط بين تاريخين، مُقرَّباً للأعلى.
     *
     * يُضاف يوم على تاريخ النهاية لأنه شامل، ثم تُقارَن الأشهر
     * الميلادية الكاملة. هذا يتجنّب انضغاط الأيام الذي يُحدثه
     * addMonthsNoOverflow عندما يتجاوز يوم البداية طول الشهر الهدف
     * (31 مايو ← 30 يونيو ← ... ← 28 مايو، فيُقحم قسطٌ ثالث عشر داخل
     * عقد من 31 مايو إلى 30 مايو).
     *
     * ويُقرَّب للأعلى كي يُنتج عقدٌ سنوي مدّته 35 شهراً ثلاث دفعات
     * (الشهر 1 و13 و25) لا دفعتين: floor(35/12)=2 و ceil(35/12)=3.
     */
    public static function installmentsBetween(
        string|DateTimeInterface $startDate,
        string|DateTimeInterface $endDate,
        string $cycle
    ): int {
        $start = Carbon::parse($startDate)->startOfDay();
        $end   = Carbon::parse($endDate)->startOfDay();

        $totalMonths = (int) $start->diffInMonths($end->copy()->addDay());

        return max(1, (int) ceil($totalMonths / self::months($cycle)));
    }
}
