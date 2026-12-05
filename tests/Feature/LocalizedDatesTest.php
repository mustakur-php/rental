<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon as SupportCarbon;
use Tests\TestCase;

/**
 * الوقت النسبي بالعربية.
 *
 * هذا ليس اختبار صياغة: الواجهة عربية من اليمين لليسار، و«2 hours ago»
 * وسطها تُقرأ كعطبٍ في النظام لا كخيارٍ لغوي. وضبط اللغة سطرٌ واحد في
 * AppServiceProvider — يُحذف بسهولة في أي إعادة ترتيب، ويختفي أثره بصمت
 * لأن لا شيء ينكسر: الصفحات تُصيَّر والاختبارات تمرّ والنصّ وحده يتغيّر.
 */
class LocalizedDatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_relative_time_is_arabic(): void
    {
        $this->assertStringContainsString('منذ', Carbon::now()->subHours(2)->diffForHumans());
    }

    public function test_the_locale_also_reaches_eloquent_dates(): void
    {
        // تواريخ الموديلات ليست Carbon\Carbon بل Illuminate\Support\Carbon.
        // لو لم تَرِث اللغة لبقيت كل شاشةٍ تقرأ من قاعدة البيانات إنجليزية
        // بينما يمرّ الاختبار أعلاه — وهو بالضبط الوهم الذي أتجنّبه هنا.
        $this->assertStringContainsString('منذ', SupportCarbon::now()->subDays(3)->diffForHumans());
    }

    public function test_a_real_screen_renders_arabic_relative_time(): void
    {
        $this->loginAsSuperAdmin();

        User::factory()->create([
            'name' => 'موظف قديم',
            'status' => 'active',
            'last_login_at' => now()->subDays(4),
        ]);

        $this->get('/users')
            ->assertOk()
            ->assertSee('منذ', false)
            ->assertDontSee('days ago');
    }

    public function test_the_app_locale_itself_is_untouched(): void
    {
        // التضييق مقصود: لا مجلد lang/ في المستودع، فجعل APP_LOCALE=ar
        // يُفرغ رسائل التحقق المدمجة. من يغيّرها لاحقاً يُسقط هذا الاختبار
        // فيرى السبب قبل أن يرى النتيجة في شاشة نموذج.
        $this->assertSame('en', app()->getLocale());
    }
}
