<?php

namespace Tests\Feature\Observability;

use App\Support\ErrorAlert;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

/**
 * تنبيه الأخطاء إلى قناة الخادم (OBS-02).
 *
 * هذا المسار من النوع الذي لا يُجرَّب حتى تحتاجه: يُكتب مرة ويُنسى، ثم
 * يقع العطل فلا يصل تنبيه — ولا أحد يعلم أن التنبيه نفسه كان معطوباً.
 * فيُختبر هنا سلوكه كاملاً: من يستحق تنبيهاً، وكبح التكرار، والتنقية.
 */
class ErrorAlertTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = storage_path('app/'.ErrorAlert::DIR);
        $this->clearSpoolPath();
    }

    protected function tearDown(): void
    {
        $this->clearSpoolPath();
        parent::tearDown();
    }

    /**
     * ينظّف المسار سواء كان مجلداً أو ملفاً.
     *
     * deleteDirectory وحدها لا تكفي: اختبار «لا ترمي» يضع ملفاً مكان
     * المجلد، فتفشل هي بصمت ويبقى الملف — فتسقط كل الاختبارات التالية
     * في كل تشغيل بعده. وقد وقع ذلك فعلاً.
     */
    private function clearSpoolPath(): void
    {
        if (is_file($this->dir)) {
            File::delete($this->dir);
        }

        File::deleteDirectory($this->dir);
    }

    // ─── من يستحق تنبيهاً ────────────────────────────

    public function test_an_unexpected_error_is_spooled(): void
    {
        ErrorAlert::record(new RuntimeException('انقطع الاتصال بقاعدة البيانات'));

        $entries = $this->spooled();

        $this->assertCount(1, $entries);
        $this->assertSame('RuntimeException', $entries[0]['class']);
        $this->assertStringContainsString('انقطع الاتصال', $entries[0]['message']);
        $this->assertStringContainsString('ErrorAlertTest.php:', $entries[0]['at_file']);
    }

    /**
     * المُزوِّد يُعيد أسماء الحالات لا كائناتها: مُزوِّدات البيانات تُنفَّذ قبل
     * إقلاع التطبيق، وبناء ValidationException يحتاج المترجم فيسقط
     * المُزوِّد كلّه بـ «A facade root has not been set».
     */
    #[DataProvider('expectedExceptions')]
    public function test_an_expected_exception_raises_no_alert(string $case): void
    {
        // تحقّقٌ فاشل أو صفحة غير موجودة يقعان عشرات المرات يومياً. لو
        // نبّهنا عليهما لصارت القناة ضجيجاً، والقناة المكتومة أسوأ من لا قناة.
        ErrorAlert::record($this->makeExpected($case));

        $this->assertSame([], $this->spooled());
    }

    public static function expectedExceptions(): array
    {
        return [
            'تحقّق فاشل'      => ['validation'],
            'غير مُوثَّق'       => ['auth'],
            'صلاحية ناقصة'    => ['forbidden'],
            'سجل غير موجود'   => ['model'],
            'صفحة غير موجودة' => ['404'],
            'طلب سيّئ 422'     => ['422'],
        ];
    }

    private function makeExpected(string $case): \Throwable
    {
        return match ($case) {
            'validation' => ValidationException::withMessages(['x' => 'y']),
            'auth'       => new AuthenticationException(),
            'forbidden'  => new AuthorizationException(),
            'model'      => new ModelNotFoundException(),
            '404'        => new NotFoundHttpException(),
            '422'        => new HttpException(422, 'لا'),
        };
    }

    public function test_a_server_side_http_error_does_raise_an_alert(): void
    {
        // 4xx شكوى من الطلب؛ و5xx عطلٌ عندنا — والفرق هو كل الفرق.
        ErrorAlert::record(new HttpException(503, 'الخدمة غير متاحة'));

        $this->assertCount(1, $this->spooled());
    }

    // ─── كبح التكرار ─────────────────────────────────

    public function test_the_same_error_alerts_once_not_on_every_occurrence(): void
    {
        $throw = fn () => new RuntimeException('حلقة خطأ');

        // الموضع نفسه في كل مرة — وهو ما تُبنى عليه البصمة
        for ($i = 0; $i < 25; $i++) {
            ErrorAlert::record($this->sameSpot());
        }

        $this->assertCount(1, $this->spooled(), 'خطأٌ واحد مكرّر أغرق القناة');
    }

    public function test_the_message_does_not_enter_the_fingerprint(): void
    {
        // «العقد ٤١٨ غير موجود» و«العقد ٥٢٩ غير موجود» خطأٌ واحد. لو دخلت
        // الرسالة البصمة لصار كل وقوع جديداً وسقط الكبح كلّه.
        ErrorAlert::record($this->sameSpot('العقد 418'));
        ErrorAlert::record($this->sameSpot('العقد 529'));

        $this->assertCount(1, $this->spooled());
    }

    public function test_a_different_place_is_a_different_error(): void
    {
        ErrorAlert::record($this->sameSpot());
        ErrorAlert::record(new RuntimeException('موضع آخر'));

        $this->assertCount(2, $this->spooled(), 'خطأان في موضعين دُمجا في واحد');
    }

    public function test_the_reminder_returns_after_the_window(): void
    {
        ErrorAlert::record($this->sameSpot());
        $this->assertCount(1, $this->spooled());

        // نُقدّم وقت آخر إرسال إلى ما قبل النافذة، كما لو مرّت ست ساعات
        foreach (File::files($this->dir.'/state') as $file) {
            File::put($file->getPathname(), (string) (time() - ErrorAlert::REMIND_SECONDS - 1));
        }

        ErrorAlert::record($this->sameSpot());

        $this->assertCount(2, $this->spooled(), 'العطل القائم نُسي بعد ست ساعات');
    }

    public function test_the_window_is_the_same_six_hours_the_server_monitor_uses(): void
    {
        $this->assertSame(6 * 3600, ErrorAlert::REMIND_SECONDS);
    }

    // ─── التنقية ─────────────────────────────────────

    public function test_an_identity_number_never_leaves_the_server(): void
    {
        // القناة طرفٌ ثالث. ورسالة خطأ قاعدة البيانات تحمل قيم الصفّ،
        // ومنها الهوية والجوال — وهي الحقول نفسها التي يمحوها CMP-01.
        $scrubbed = ErrorAlert::scrub("Duplicate entry '1098234567' for key 'tenants_national_id_unique'");

        $this->assertStringNotContainsString('1098234567', $scrubbed);
        $this->assertStringContainsString('<رقم>', $scrubbed);
    }

    public function test_a_mobile_number_and_an_email_are_scrubbed(): void
    {
        $scrubbed = ErrorAlert::scrub('فشل الإرسال إلى mustafa@example.com والجوال 0551234567');

        $this->assertStringNotContainsString('mustafa@example.com', $scrubbed);
        $this->assertStringNotContainsString('0551234567', $scrubbed);
        $this->assertStringContainsString('<بريد>', $scrubbed);
        $this->assertStringContainsString('<رقم>', $scrubbed);
    }

    public function test_short_numbers_survive_because_they_are_not_personal(): void
    {
        // لو نقّينا كل رقم لصار التنبيه بلا معنى: السطر ورمز الحالة
        // والعدد كلّها أرقام قصيرة، وهي ما يُفيد في تحديد العطل.
        $this->assertStringContainsString('503', ErrorAlert::scrub('رمز 503 على السطر 412'));
        $this->assertStringContainsString('412', ErrorAlert::scrub('رمز 503 على السطر 412'));
    }

    public function test_the_scrubbing_runs_before_the_entry_is_written(): void
    {
        // لا يكفي أن scrub تعمل: المهم أنها على المسار. مرّةٌ نُسي فيها
        // النداء تكفي لتسريب كل رسالة خطأ.
        ErrorAlert::record(new RuntimeException("هوية 1098234567 مكرّرة"));

        $raw = File::get(storage_path('app/'.ErrorAlert::SPOOL));

        $this->assertStringNotContainsString('1098234567', $raw);
    }

    public function test_a_long_message_is_truncated(): void
    {
        $scrubbed = ErrorAlert::scrub(str_repeat('ط', 900));

        $this->assertLessThan(320, mb_strlen($scrubbed));
    }

    // ─── الصياغة والصمود ────────────────────────────

    public function test_the_entry_carries_the_text_the_drain_will_send(): void
    {
        // الساحب سكربت bash لا يصوغ شيئاً: يقرأ .text ويُرسله. فلو غاب
        // المفتاح لصار على الساحب أن يصوغ، وصارت الصياغة في موضعين.
        ErrorAlert::record(new RuntimeException('عطل'));

        $entry = $this->spooled()[0];

        $this->assertArrayHasKey('text', $entry);
        $this->assertStringContainsString('RuntimeException', $entry['text']);
        $this->assertStringContainsString('عطل', $entry['text']);
    }

    public function test_recording_never_throws_even_with_an_unwritable_directory(): void
    {
        // تُنادى من معالج الاستثناءات: لو رمت لأخفت الخطأ الأصلي وأسقطت
        // الطلب مرتين.
        File::put($this->dir, 'ملفٌ مكان المجلد');

        ErrorAlert::record(new RuntimeException('عطل والمجلد معطوب'));

        $this->assertTrue(true, 'لم تُرمَ — وهو المطلوب');
    }

    public function test_the_laravel_handler_is_wired_to_the_spool(): void
    {
        // الصفّ قد يكون سليماً وغير موصول. فنمرّ على معالج لارافيل نفسه.
        report(new RuntimeException('مرّ من المعالج'));

        $entries = $this->spooled();

        $this->assertCount(1, $entries, 'معالج لارافيل لا يُغذّي ملف الانتظار');
        $this->assertStringContainsString('مرّ من المعالج', $entries[0]['message']);
    }

    // ─── التهيئة ─────────────────────────────────────

    /** يرمي من السطر نفسه في كل نداء، فتتساوى البصمة */
    private function sameSpot(string $message = 'ثابت'): RuntimeException
    {
        return new RuntimeException($message);
    }

    /** @return array<int,array<string,mixed>> */
    private function spooled(): array
    {
        $file = storage_path('app/'.ErrorAlert::SPOOL);

        if (! is_file($file)) {
            return [];
        }

        return array_map(
            fn (string $line) => json_decode($line, true),
            array_filter(explode(PHP_EOL, File::get($file)))
        );
    }
}
