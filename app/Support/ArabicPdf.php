<?php

namespace App\Support;

use Mpdf\Mpdf;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * تصيير PDF عربي بـ mPDF.
 *
 * استُخرج من ReportsDashboard حين لزم تصدير ثانٍ (نسخة بيانات صاحب
 * البيانات، CMP-03): التهيئة ستون سطراً فيها تفصيلتان كلّفتا جلسةً
 * كاملة لتُكتشَفا، ونسخُها في كومبوننت ثانٍ يعني أن تصحيح إحداهما
 * لاحقاً يُصحَّح في موضع ويُنسى في الآخر — وهو عين الازدواج الذي
 * أزاله ARC-05.
 */
class ArabicPdf
{
    /**
     * @param  string  $format  مقاس mPDF: 'A4' أو 'A4-L' للأفقي
     */
    public static function bytes(string $html, string $format = 'A4'): string
    {
        // mPDF يكتب ملفاته المؤقتة داخل vendor/ افتراضياً، و composer
        // install يعيد إنشاء المجلد بملكية مستخدم النشر فيفقد php-fpm
        // حق الكتابة — أي أن كل ترقية تكسر تصدير PDF بصمت. نُخرجه إلى
        // storage حيث الملكية مضبوطة.
        $tempDir = storage_path('app/mpdf');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0775, true);
        }

        $mpdf = new Mpdf([
            'mode'         => 'utf-8',
            'format'       => $format,
            'direction'    => 'rtl',
            'default_font' => 'cairo',
            'tempDir'      => $tempDir,
            'fontDir'      => [storage_path('fonts/')],
            'fontdata'     => [
                'cairo' => [
                    'R' => 'Cairo-Regular.ttf',
                    // 0xFF إلزامية لتشبيك الحروف العربية. قيست القيم من
                    // 0x00 إلى 0x7F على هذا الإصدار وهذا الخط فأنتجت
                    // كلها مخرجاً متطابقاً بايتاً ببايت — أي حروفاً
                    // مفككة. مسار التشكيل لا يعمل إلا بالقناع الكامل.
                    //
                    // والقناع الكامل يُفعّل أيضاً تموضع العلامات، فيصل
                    // mPDF إلى مسار MarkGlyphSets غير المنفَّذ عنده
                    // ويرمي استثناءً. لذلك يُنزَع التشكيل من النص قبل
                    // التصيير بدل تعطيل السمات.
                    'useOTL'     => 0xFF,
                    'useKashida' => 75,
                ],
            ],
            'margin_top'    => 15,
            'margin_bottom' => 15,
            'margin_left'   => 15,
            'margin_right'  => 15,
        ]);

        $mpdf->WriteHTML(self::stripDiacritics($html));

        return (string) $mpdf->Output('', 'S');
    }

    public static function download(string $html, string $filename, string $format = 'A4'): StreamedResponse
    {
        $bytes = self::bytes($html, $format);

        return response()->streamDownload(
            fn () => print($bytes),
            $filename.'.pdf',
            ['Content-Type' => 'application/pdf']
        );
    }

    /**
     * يُزيل التشكيل العربي قبل التصيير.
     *
     * mPDF يحتاج القناع 0xFF لتشبيك الحروف، لكن القناع نفسه يُفعّل
     * تموضع العلامات فيرمي استثناء MarkGlyphSets مع خط Cairo. فشدّة
     * واحدة في كلمة "المحصّل" كانت تُسقط تصدير تبويبَي الصافي والوارد
     * بالكامل.
     *
     * التشكيل زخرفي لا يحمل معنى هنا، ونزعه يُبقي التشبيك سليماً ويزيل
     * سبب الاستثناء — بدل أن يُعالَج العنوان وحده ويبقى أي اسم أو
     * ملاحظة فيها تشكيل قنبلةً موقوتة.
     *
     * تُستهدف علامات التشكيل المركّبة وحدها، فلا تمسّ الحروف ولا وسوم
     * HTML.
     */
    public static function stripDiacritics(string $html): string
    {
        return preg_replace(
            '/[\x{0610}-\x{061A}\x{064B}-\x{065F}\x{0670}\x{06D6}-\x{06DC}\x{06DF}-\x{06E8}\x{06EA}-\x{06ED}]/u',
            '',
            $html
        ) ?? $html;
    }
}
