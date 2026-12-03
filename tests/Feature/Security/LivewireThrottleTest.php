<?php

namespace Tests\Feature\Security;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Tests\TestCase;

/**
 * كل تفاعل في النظام يمرّ عبر نقطة تحديث Livewire. كانت بلا حدّ،
 * والخادم يشغّل php-fpm بـ pm.max_children = 5 — فجلسة واحدة تضربها
 * بالتوازي تُسقط الموقع عن الجميع بحساب مصرَّح له، بلا ثغرة.
 *
 * الحدّ إعداد، وأسهل ما يُفقد بصمت. الأخطر أن مسار Livewire 4 معتّم
 * ويولّده الإطار (livewire-XXXXXXXX/update): مسار مكتوب بيدنا يُسجَّل
 * بنجاح ولا يناديه جافاسكربت أبداً، فيبدو الحدّ مطبّقاً وهو معطّل.
 * هذه الاختبارات تثبّت أنه على المسار الذي يُستخدم فعلاً.
 */
class LivewireThrottleTest extends TestCase
{
    use RefreshDatabase;

    /** الـ URI الذي يُرسل إليه جافاسكربت كل تفاعل */
    private function updateUri(): string
    {
        return app(HandleRequests::class)->getUpdateUri();
    }

    /**
     * المسار الذي يُطابِق ذلك الـ URI فعلاً. الربط بينهما هو جوهر
     * الاختبار: مسار محدود لا يناديه أحد لا يحمي شيئاً.
     */
    private function updateRoute(): \Illuminate\Routing\Route
    {
        $uri   = ltrim($this->updateUri(), '/');
        $route = collect(Route::getRoutes()->getRoutes())
            ->first(fn ($r) => $r->uri() === $uri && in_array('POST', $r->methods(), true));

        $this->assertNotNull($route, "لا مسار POST يُطابِق {$uri}");

        return $route;
    }

    /** طلب حقيقي بمستخدم مربوط — request() في الاختبار لا يعرف actingAs */
    private function requestAs(?User $user): Request
    {
        $request = Request::create('/', 'POST');
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    public function test_the_live_update_endpoint_is_throttled(): void
    {
        $this->assertContains(
            'throttle:livewire',
            $this->updateRoute()->gatherMiddleware(),
            'نقطة تحديث Livewire بلا حدّ لمعدّل الطلبات'
        );
    }

    public function test_throttling_did_not_cost_csrf_or_the_header_guard(): void
    {
        // المسار المخصّص هو نقطة الفقدان المحتملة: لو سقطت مجموعة web
        // لذهبت حماية CSRF عن النقطة التي يمرّ منها كل فعل في النظام.
        $middleware = $this->updateRoute()->gatherMiddleware();

        $this->assertContains('web', $middleware);
        $this->assertContains(\Livewire\Mechanisms\HandleRequests\RequireLivewireHeaders::class, $middleware);
    }

    public function test_an_authenticated_user_is_limited_by_id_not_by_ip(): void
    {
        // مكتب كامل خلف NAT واحد كان سيتشارك حدّاً واحداً لو حُدّ بالـ IP
        $user  = User::factory()->create(['status' => 'active']);
        $limit = RateLimiter::limiter('livewire')($this->requestAs($user));

        $this->assertSame(300, $limit->maxAttempts);
        $this->assertSame('livewire-user:'.$user->id, $limit->key);
    }

    public function test_a_guest_is_limited_more_tightly_and_by_ip(): void
    {
        $limit = RateLimiter::limiter('livewire')($this->requestAs(null));

        $this->assertSame(60, $limit->maxAttempts);
        $this->assertStringStartsWith('livewire-ip:', $limit->key);
    }

    public function test_two_users_do_not_consume_each_others_quota(): void
    {
        $first  = User::factory()->create(['status' => 'active']);
        $second = User::factory()->create(['status' => 'active']);

        $limiter = RateLimiter::limiter('livewire');

        $this->assertNotSame(
            $limiter($this->requestAs($first))->key,
            $limiter($this->requestAs($second))->key
        );
    }

    public function test_exceeding_the_limit_returns_429_in_arabic(): void
    {
        // نضيّق الحدّ لهذا الاختبار: الوسيط يحلّ المحدِّد بالاسم وقت
        // الطلب، فإعادة تعريفه هنا تسري على المسار الحقيقي.
        RateLimiter::for('livewire', fn () => Limit::perMinute(1)->by('throttle-test'));

        $this->actingAs(User::factory()->create(['status' => 'active']));

        $uri     = $this->updateUri();
        $headers = ['X-Livewire' => 'true', 'Accept' => 'text/html'];

        // الطلب الأول يستهلك الحصة. حمولته ناقصة فيفشل بعد الوسيط،
        // وهذا مقصود: المهم أن الوسيط عدّه.
        $this->postJson($uri, ['components' => []], $headers);

        $second = $this->postJson($uri, ['components' => []], $headers);

        $second->assertStatus(429);
        $second->assertSee('طلبات كثيرة في وقت قصير', false);
        $this->assertNotEmpty($second->headers->get('Retry-After'));
    }
}
