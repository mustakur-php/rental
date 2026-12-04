<?php

namespace App\Support;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * تنبيه الأخطاء إلى قناة الخادم (OBS-02).
 *
 * كان الخطأ يُكتب في ملف سجلّ لا يقرأه أحد إلا من دخل بـ SSH، فالعطل
 * يُكتشف من شكوى مستخدم لا من النظام.
 *
 * ولم نُدخل Sentry ولا خدمة مستضافة: على الخادم أصلاً قناة تنبيه مبنية
 * (/usr/local/sbin/sc-notify) يستعملها رصد الخادم، ولها انضباطٌ يُحتذى —
 * تنبيهٌ عند تغيّر الحالة لا في كل تشغيل. فنستعملها هي.
 *
 * والتوكن محجوز للـ root بصلاحية 600، والتطبيق يعمل بـ www-data، فلا
 * يقرؤه ولا يُشغّل الساعي. فالتطبيق يكتب في ملف انتظار يملكه، وكرونٌ
 * بالـ root يسحبه ويمرّره للقناة. التوكن لا يغادر الـ root.
 *
 * ‼ كل حالة هذا الصفّ في ملفات عادية: لا قاعدة بيانات ولا كاش ولا طابور.
 * وذلك متعمَّد — مخزن الكاش هنا 'database'، فلو حفظنا فيه حالة التكرار
 * لسقط التنبيه في انقطاع قاعدة البيانات، وهو أوّل ما نريد أن نُنبَّه له.
 * المسار كلّه يجب أن يصمد حين يكون المعطوب هو ما يعتمد عليه غيره.
 */
class ErrorAlert
{
    /** مجلد الانتظار والحالة، داخل storage لأنه ما يملكه www-data */
    public const DIR = 'alerts';

    /** ملف الانتظار: سطر JSON لكل تنبيه، يسحبه الكرون ويُفرغه */
    public const SPOOL = self::DIR.'/pending.jsonl';

    /**
     * يُعاد التذكير بالخطأ نفسه كل ست ساعات لا أكثر — نفس مدة sc-check.
     * تنبيهٌ على كل وقوع يُغرق القناة في حلقة خطأ واحدة، والقناة المكتومة
     * أسوأ من لا قناة.
     */
    public const REMIND_SECONDS = 6 * 3600;

    /** الرسالة تُقتطع: التنبيه إشارةٌ إلى موضع العطل لا نسخةٌ من الأثر */
    private const MESSAGE_MAX = 300;

    /**
     * أخطاء متوقَّعة: جزءٌ من التشغيل العادي لا عطلٌ يُنبَّه له. تحقّقٌ
     * فاشل أو صفحة غير موجودة أو صلاحية ناقصة تقع عشرات المرات يومياً.
     */
    private const EXPECTED = [
        ValidationException::class,
        AuthenticationException::class,
        AuthorizationException::class,
        ModelNotFoundException::class,
        ThrottleRequestsException::class,
        TokenMismatchException::class,
    ];

    /**
     * يُسجّل الخطأ في ملف الانتظار إن كان يستحق تنبيهاً.
     *
     * لا يرمي أبداً: هذه الدالة تُنادى من معالج الاستثناءات، فخطؤها يُخفي
     * الخطأ الأصلي ويُسقط الطلب مرتين.
     */
    public static function record(Throwable $e): void
    {
        try {
            if (! self::shouldReport($e)) {
                return;
            }

            $fingerprint = self::fingerprint($e);

            if (! self::dueFor($fingerprint)) {
                return;
            }

            $entry = [
                'at'          => now()->toIso8601String(),
                'fingerprint' => $fingerprint,
                'class'       => class_basename($e),
                'message'     => self::scrub($e->getMessage()),
                'at_file'     => self::relative($e->getFile()).':'.$e->getLine(),
                'context'     => self::context(),
            ];

            // النصّ المُرسَل يُبنى هنا لا في الساحب: الساحب سكربت bash،
            // ولو صاغ الرسالة بنفسه لصارت الصياغة في موضعين يتباعدان —
            // وأحدهما بلا اختبار.
            self::spool($entry + ['text' => self::format($entry)]);
        } catch (Throwable) {
            // التنبيه خدمةٌ ثانوية: فشلُه لا يُسقط الطلب ولا يحجب السجل
        }
    }

    // ─── القرار ──────────────────────────────────────

    private static function shouldReport(Throwable $e): bool
    {
        foreach (self::EXPECTED as $expected) {
            if ($e instanceof $expected) {
                return false;
            }
        }

        // 4xx شكوى من الطلب لا عطل في الخادم؛ و5xx عطلٌ يُنبَّه له
        if ($e instanceof HttpExceptionInterface) {
            return $e->getStatusCode() >= 500;
        }

        return true;
    }

    /**
     * بصمة الخطأ: نوعه وموضعه، لا رسالته.
     *
     * الرسالة تحمل عادةً معرّفاً متغيّراً («العقد 418 غير موجود»)، فلو
     * دخلت البصمة لصار كل وقوع خطأً «جديداً» وسقط كبح التكرار كلّه.
     */
    private static function fingerprint(Throwable $e): string
    {
        return substr(sha1($e::class.'|'.$e->getFile().'|'.$e->getLine()), 0, 16);
    }

    /** هل حان تنبيهٌ لهذه البصمة؟ يكتب وقت الإرسال إن حان. */
    private static function dueFor(string $fingerprint): bool
    {
        $file = storage_path('app/'.self::DIR.'/state/'.$fingerprint);

        if (! is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }

        $last = is_file($file) ? (int) @file_get_contents($file) : 0;

        if ($last > 0 && (time() - $last) < self::REMIND_SECONDS) {
            return false;
        }

        // يُكتب قبل الإرسال لا بعده: طلبان متزامنان على الخطأ نفسه
        // يُنتجان تنبيهين لو أجّلنا الكتابة.
        @file_put_contents($file, (string) time(), LOCK_EX);

        return true;
    }

    // ─── التنقية ─────────────────────────────────────

    /**
     * يُنقّي ما قد يحمل بياناً شخصياً قبل أن يغادر الخادم.
     *
     * رسالة الاستثناء ليست نصّاً محايداً: خطأ قاعدة بيانات قد يحمل قيم
     * الصفّ، ومنها الجوال والبريد والهوية. والقناة طرفٌ ثالث — أرسلنا
     * إليها إشارةً إلى موضع العطل لا محتوى الصفّ.
     */
    public static function scrub(string $text): string
    {
        // البريد قبل الأرقام: نمط الأرقام قد يقطع البريد فيُفلت جزؤه
        $text = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', '<بريد>', $text);

        // كل سلسلة من تسع خانات أو أكثر: الهوية عشر، والجوال عشر،
        // والسجل التجاري عشر. والتواريخ والمعرّفات أقصر من ذلك.
        $text = preg_replace('/\d{9,}/u', '<رقم>', $text);

        $text = trim(preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > self::MESSAGE_MAX
            ? mb_substr($text, 0, self::MESSAGE_MAX).'…'
            : $text;
    }

    /** الطلب الذي وقع فيه الخطأ — مساره وطريقته، بلا حمولته ولا هويّة صاحبه */
    private static function context(): string
    {
        if (app()->runningInConsole()) {
            return 'console';
        }

        try {
            $request = request();

            // المسار قد يحمل معرّفاً في الرابط، والمعرّف ليس بياناً شخصياً
            // لكن النمط يُنقّيه إن طال.
            return $request->method().' '.self::scrub('/'.ltrim($request->path(), '/'));
        } catch (Throwable) {
            return 'unknown';
        }
    }

    private static function relative(string $path): string
    {
        return str_replace([base_path().DIRECTORY_SEPARATOR, '\\'], ['', '/'], $path);
    }

    // ─── الكتابة ─────────────────────────────────────

    private static function spool(array $entry): void
    {
        $file = storage_path('app/'.self::SPOOL);

        if (! is_dir(dirname($file))) {
            @mkdir(dirname($file), 0775, true);
        }

        // سطرٌ واحد لكل تنبيه و LOCK_EX: الكرون يقرأ الملف ويُفرغه، وطلبٌ
        // يكتب في اللحظة نفسها لا يجب أن يُنتج سطراً نصفه مقطوع.
        @file_put_contents(
            $file,
            json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    /** نصّ التنبيه كما يُرسَل — يبنيه الساحب، ويُختبر هنا */
    public static function format(array $entry): string
    {
        return sprintf(
            '⚠ %s — %s | %s | %s',
            $entry['class'] ?? 'Throwable',
            $entry['message'] ?? '',
            $entry['at_file'] ?? '?',
            $entry['context'] ?? '?'
        );
    }
}
