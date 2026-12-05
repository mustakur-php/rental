<?php

namespace App\Http\Controllers\Api\V1\Staff;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * قواسم مشتركة لنقاط القراءة.
 *
 * الترقيم والحدّ الأعلى له في موضع واحد لا في كل متحكّم: حدٌّ منسيٌّ في
 * نقطةٍ واحدة يكفي لأن يُطلب 100000 صفّ في طلبٍ واحد فيسقط الخادم —
 * وهو أسهل ما يُفعل بـ API مفتوح.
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
}
