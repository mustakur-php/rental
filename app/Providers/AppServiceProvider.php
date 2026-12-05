<?php

namespace App\Providers;

use App\Domains\Map\Livewire\PropertyMapBoard;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // تسجيل مكوّنات Livewire الموجودة خارج App\Livewire
        Livewire::component('property-map-board', PropertyMapBoard::class);

        $this->localizeRelativeDates();
        $this->throttleLivewireEndpoint();
        $this->throttleApiEndpoints();
    }

    /**
     * الوقت النسبي بالعربية.
     *
     * الواجهة عربية بالكامل من اليمين لليسار، و diffForHumans كانت تطبع
     * «2 hours ago» و«3 days» وسطها في ستة مواضع: مركز التنبيهات (مرتان)
     * وسجل الحركات وشاشة المستخدمين وتحذير المزامنة وشاشة الأجهزة.
     *
     * ولغة Carbon وحدها لا APP_LOCALE: لا يوجد مجلد lang/ في هذا المستودع،
     * فالنظام يعتمد على رسائل لارافيل الإنجليزية المدمجة. جعل APP_LOCALE=ar
     * بلا ترجماتٍ منصَّبة يُفرغ رسائل التحقق من النموذج — إصلاحُ تاريخٍ
     * يكسر كل رسالة خطأ في كل نموذج. فالتضييق على Carbon مقصود.
     */
    private function localizeRelativeDates(): void
    {
        Carbon::setLocale('ar');
    }

    /**
     * كل تفاعل في النظام يمرّ عبر POST /livewire/update، وكان بلا أي حدّ.
     * الخادم يشغّل php-fpm بـ pm.max_children = 5، فجلسة واحدة تضرب
     * النقطة بالتوازي تكفي لاستهلاك العمّال الخمسة وإسقاط الموقع عن
     * بقية المستخدمين — بحساب مستخدم مُصرَّح له، بلا ثغرة ولا اختراق.
     *
     * اخترتُ الحدود من قياس لا من تقدير: في الواجهة 56 ارتباط
     * wire:model.live بلا debounce، وافتراضي Livewire للنص 150ms، فأقصى
     * دقيقة مشروعة متطرفة (كتابة متصلة + فلاتر + مودالات) تقارب 150
     * طلباً. 300 تُبقي ضعف الهامش وتحدّ المهاجم عند 5 طلبات/ثانية.
     */
    /**
     * كبح واجهة الـ API.
     *
     * مجموعة api في لارافيل ١١ وما بعده لا تحمل throttle افتراضاً — خلافاً
     * لما يُفترض — فنقاط القراءة كانت بلا حدٍّ إلا نقطة الدخول. والخادم
     * نفسه الذي يشغّل الواجهة بـ pm.max_children = 5: رمزٌ واحد يضرب
     * نقطةً بالتوازي يُسقط الموقع عن بقية المستخدمين، بحسابٍ مُصرَّح له.
     *
     * والحدّ بالرمز لا بالمستخدم: موظف له جوّال ولوحي لا يجب أن يُحدّ
     * أحدهما بسبب الآخر، ورمزٌ مسروق يُحدّ وحده فلا يُعطّل صاحبه.
     */
    private function throttleApiEndpoints(): void
    {
        RateLimiter::for('api', function (Request $request) {
            if ($token = $request->user()?->currentAccessToken()) {
                return Limit::perMinute(120)->by('api-token:'.$token->id);
            }

            if ($user = $request->user()) {
                return Limit::perMinute(120)->by('api-user:'.$user->id);
            }

            // بلا توثيق: الدخول وما يُرفض بـ 401. أضيق، لأن لا حاجة
            // مشروعة لأكثر من ذلك.
            return Limit::perMinute(30)->by('api-ip:'.$request->ip());
        });

        // الكتابة المالية: 20 في الدقيقة. محاسبٌ يُدخل دفعةً كل عشر ثوانٍ
        // متواصلةً لا يقترب من الحدّ، ورمزٌ مسروق لا يكتب مئة سطرٍ قبل أن
        // يُلاحَظ. والحدّ بالرمز لا بالمستخدم، كحدّ القراءة.
        RateLimiter::for('api-write', function (Request $request) {
            if ($token = $request->user()?->currentAccessToken()) {
                return Limit::perMinute(20)->by('api-write-token:'.$token->id);
            }

            if ($user = $request->user()) {
                return Limit::perMinute(20)->by('api-write-user:'.$user->id);
            }

            return Limit::perMinute(5)->by('api-write-ip:'.$request->ip());
        });
    }

    private function throttleLivewireEndpoint(): void
    {
        RateLimiter::for('livewire', function (Request $request) {
            // المستخدم المُصرَّح له يُحدّ بمعرّفه لا بعنوانه: مكتب كامل
            // خلف NAT واحد كان سيتشارك حدّاً واحداً لو حددنا بالـ IP.
            if ($user = $request->user()) {
                return Limit::perMinute(300)->by('livewire-user:'.$user->id);
            }

            // الزائر لا يصل النقطة إلا من صفحة الدخول، وحاجته قليلة
            return Limit::perMinute(60)->by('livewire-ip:'.$request->ip());
        });

        // المسار يأتي من Livewire ولا يُكتب بيدنا: الإصدار 4 يولّد نقطةً
        // معتّمة (livewire-XXXXXXXX/update) وهي ما ينادي جافاسكربت. مسار
        // مكتوب يدوياً يُسجَّل بنجاح ولا يناديه أحد، فيبدو الحدّ مطبّقاً
        // وهو معطّل تماماً. setUpdateRoute يُلحق web و RequireLivewireHeaders
        // بنفسه، فلا تفقد النقطة حماية CSRF ولا حارس الترويسات.
        Livewire::setUpdateRoute(
            fn ($handle, $path) => Route::post($path, $handle)
                ->middleware('throttle:livewire')
        );
    }
}
