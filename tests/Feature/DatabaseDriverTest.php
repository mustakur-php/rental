<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * يُثبت أن المجموعة تعمل على المحرّك المقصود.
 *
 * الإنتاج على MySQL والاختبارات كانت كلها على SQLite، فمسار MySQL في
 * الترحيلات لم يُنفَّذ قطّ. أُضيفت وظيفة MySQL إلى CI، لكن تهيئتها
 * هشّة بطبعها: phpunit.xml يحمل <env name="DB_CONNECTION" value="sqlite">،
 * و PHPUnit لا يتجاوز متغيّر بيئةٍ قائماً إلا بـ force="true" — فلو
 * تغيّر ذلك يوماً، لعملت وظيفة MySQL على SQLite بصمت وأعطت خضرةً
 * كاذبة على المسار الذي أُنشئت لأجله.
 *
 * فيُمرَّر EXPECTED_DB_DRIVER في الوظيفة، ويُسقط هذا الاختبار الوظيفة
 * إن لم يكن المحرّك هو المطلوب.
 */
class DatabaseDriverTest extends TestCase
{
    public function test_the_suite_runs_on_the_expected_driver(): void
    {
        $expected = env('EXPECTED_DB_DRIVER');

        if (! $expected) {
            $this->markTestSkipped('لا محرّك مطلوب محدَّداً — تشغيل محلي.');
        }

        $this->assertSame(
            $expected,
            DB::connection()->getDriverName(),
            'الوظيفة تطلب محرّكاً وتعمل على آخر — فحصُها لا يعني شيئاً'
        );
    }
}
