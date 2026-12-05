<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Support\Api\IdempotencyKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * قواسم مشتركة لنقاط القراءة والكتابة.
 *
 * الترقيم والحدّ الأعلى له في موضع واحد لا في كل متحكّم: حدٌّ منسيٌّ في
 * نقطةٍ واحدة يكفي لأن يُطلب 100000 صفّ في طلبٍ واحد فيسقط الخادم —
 * وهو أسهل ما يُفعل بـ API مفتوح.
 *
 * ومنع التكرار هنا للسبب نفسه: مسلكان له يعني أن ثالثاً يختار أحدهما
 * بلا سبب ثم تتباعد الثلاثة — وهو ما حدث في هذا المستودع مرّتين سلفاً.
 */
abstract class ApiController
{
    /** الافتراض معتدل، والحدّ الأعلى صارم */
    private const PER_PAGE_DEFAULT = 25;

    private const PER_PAGE_MAX = 100;

    protected function perPage(Request $request): int
    {
        $asked = (int) $request->integer('per_page', self::PER_PAGE_DEFAULT);

        if ($asked < 1) {
            $asked = self::PER_PAGE_DEFAULT;
        }

        return min($asked, self::PER_PAGE_MAX);
    }

    /**
     * يُصفّح الاستعلام ويُغلّفه بالمورد، مع إبقاء معامِلات الطلب في
     * روابط الصفحات — بلا ذلك تفقد الصفحة الثانية الفلتر.
     *
     * @param  class-string<\Illuminate\Http\Resources\Json\JsonResource>  $resource
     */
    protected function paginated(
        Request $request,
        Builder $query,
        string $resource
    ): AnonymousResourceCollection {
        $page = $query
            ->paginate($this->perPage($request))
            ->appends($request->query());

        return $resource::collection($page);
    }

    /**
     * فلاتر مشتركة: البحث النصّي والأرشفة.
     *
     * الأرشفة مستثناة افتراضاً لأن الشاشات اليومية تُخفيها، ومضمومةٌ
     * بطلبٍ صريح لأن الدين لا يسقط بالأرشفة (DEC-02). والافتراض يُسمّى
     * هنا مرةً واحدة كي لا يختلف بين نقطةٍ وأخرى.
     */
    protected function applyArchiveFilter(Request $request, Builder $query): Builder
    {
        if (! $request->boolean('include_archived')) {
            $query->whereNull('archived_at');
        }

        return $query;
    }

    /**
     * يُنفّذ كتابةً مرةً واحدة مهما أُعيد الطلب.
     *
     * الجوّال يُعيد الإرسال حين ينقطع الرد قبل وصوله، وهو سلوكٌ صحيح من
     * العميل لا خطأ. ومن غير هذا، إعادةُ إرسالٍ واحدة تعني مالاً مُحتسَباً
     * مرتين لا يُكتشف إلا عند المطابقة البنكية.
     *
     * وطبقتان لا واحدة: الفحص المسبق يلتقط الإعادة الهادئة بقراءةٍ
     * مفهرسة، والقيد الفريد — وهو الحارس الفعلي — يلتقط التوازي الحقيقي.
     * حذفُ الفحص يُبقي السلوك صحيحاً ويُغلي كلفة المسار الساخن؛ حذفُ
     * القيد يفتح الباب الذي بُني كلُّ هذا لإغلاقه.
     *
     * الإعادة تُرجع 200 لا 201: العميل يحتاج أن يُفرّق بين «سُجّلت الآن»
     * و«كانت مسجّلة»، وإلا عدّ كل إعادةِ إرسالٍ عمليةً جديدة في واجهته.
     *
     * @param  class-string<JsonResource>  $resource
     * @param  \Closure(string):\Illuminate\Database\Eloquent\Model  $work
     */
    protected function idempotent(Request $request, string $clientKey, string $resource, \Closure $work)
    {
        $key = IdempotencyKey::scopedFor($request->user(), $clientKey);

        if ($subject = IdempotencyKey::subjectFor($key)) {
            return $this->replayed($resource, $subject);
        }

        try {
            $subject = $work($key);
        } catch (QueryException $e) {
            // طلبٌ موازٍ سبقنا بالمفتاح نفسه. لا نفحص رمز الخطأ لأنه
            // يختلف بين MySQL و SQLite: نسأل الجدول، فإن وُجد الكيان
            // فالسباق هو التفسير؛ وإلا فالخطأ شيءٌ آخر ولا نبتلعه.
            if ($raced = IdempotencyKey::subjectFor($key)) {
                return $this->replayed($resource, $raced);
            }

            throw $e;
        }

        return $resource::make($subject)
            ->additional(['replayed' => false])
            ->response()
            ->setStatusCode(201);
    }

    private function replayed(string $resource, Model $subject)
    {
        return $resource::make($subject)
            ->additional(['replayed' => true])
            ->response()
            ->setStatusCode(200);
    }
}
