<?php

use App\Http\Controllers\Api\V1\Staff\AuthController;
use App\Http\Controllers\Api\V1\Staff\ContractController;
use App\Http\Controllers\Api\V1\Staff\LeaseScheduleController;
use App\Http\Controllers\Api\V1\Staff\PaymentController;
use App\Http\Controllers\Api\V1\Staff\PropertyController;
use App\Http\Controllers\Api\V1\Staff\TenantController;
use App\Http\Controllers\Api\V1\Staff\UnitController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| واجهة الموظفين — الإصدار الأول (قراءة)
|--------------------------------------------------------------------------
|
| البادئة staff ليست زينةً في المسار: تطبيق المستأجرين مخطَّطٌ لاحقاً،
| ومستأجرٌ ليس موظفاً بصلاحيات أقل — هو جهةٌ أخرى لا ترى إلا عقودها.
| فخلط الاثنين في شجرةٍ واحدة يجعل كل نقطةٍ مسؤولةً عن التمييز بينهما،
| وهو بالضبط ما يُنسى في نقطةٍ واحدة فتُفتح بيانات غيره. الفصل من أول
| سطر أرخص من فصلٍ بعد أن تُكتب عشرون نقطة.
|
| وكل نقطة محروسة بـ api.can: قدرةٌ في الرمز وصلاحيةٌ في الدور معاً.
| ولا تُترك نقطة بـ auth:sanctum وحدها — ذلك يعني «أي موظف مُوثَّق»،
| وهو ليس تفويضاً.
|
*/

// throttle:api يُطبَّق صراحةً: مجموعة api في لارافيل ١١ وما بعده لا
// تحمله افتراضاً، فالاعتماد على «المجموعة تكبح» يترك النقاط مفتوحة.
Route::prefix('v1/staff')->middleware('throttle:api')->group(function () {

    // الدخول: بلا رمز بطبيعته، ومكبوحٌ لذلك. الكبح مزدوج — داخل
    // المتحكّم بالبريد والعنوان، وهنا بالعنوان وحده ليُحدّ الضغط قبل
    // أن يصل إلى قاعدة البيانات أصلاً.
    Route::post('login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('api.staff.login');

    Route::middleware('auth:sanctum')->group(function () {

        // me ولا حارس صلاحية عليها: كل موظف مُوثَّق يحقّ له أن يعرف من
        // هو وما قدرات رمزه. وهي أول ما يستدعيه التطبيق ليبني قائمته.
        Route::get('me', [AuthController::class, 'me'])->name('api.staff.me');
        Route::post('logout', [AuthController::class, 'logout'])->name('api.staff.logout');

        Route::middleware('api.can:properties.view')->group(function () {
            Route::get('properties', [PropertyController::class, 'index']);
            Route::get('properties/{property}', [PropertyController::class, 'show']);
        });

        Route::middleware('api.can:units.view')->group(function () {
            Route::get('units', [UnitController::class, 'index']);
            Route::get('units/{unit}', [UnitController::class, 'show']);
        });

        Route::middleware('api.can:tenants.view')->group(function () {
            Route::get('tenants', [TenantController::class, 'index']);
            Route::get('tenants/{tenant}', [TenantController::class, 'show']);
        });

        Route::middleware('api.can:contracts.view')->group(function () {
            Route::get('contracts', [ContractController::class, 'index']);
            Route::get('contracts/{contract}', [ContractController::class, 'show']);
        });

        Route::middleware('api.can:payments.view')->group(function () {
            Route::get('payments', [PaymentController::class, 'index']);
            Route::get('payments/{payment}', [PaymentController::class, 'show']);

            // أقساط الملاك: ما يدفعه المكتب لا ما يُحصَّل منه. مسارٌ
            // منفصل لأنه كيانٌ آخر — بلا صفّ دفعة وبلا قيد معاكس —
            // وصلاحيةٌ واحدة لأن الشاشة توحّدهما تحت payments.
            Route::get('lease-schedules', [LeaseScheduleController::class, 'index']);
            Route::get('lease-schedules/{leaseSchedule}', [LeaseScheduleController::class, 'show']);
        });

        // ── الكتابة ──────────────────────────────────
        //
        // كبحٌ أضيق من القراءة: 120 قراءةً في الدقيقة طلبٌ مشروع من
        // شاشةٍ تتصفّح، و120 كتابةً مالية في الدقيقة ليست عملاً بشرياً
        // بحال. ورمزٌ مسروق يُقرأ منه ضرر، ويُكتب به ضررٌ لا يُلغى
        // إلا بقيدٍ معاكس لكل سطر.
        Route::middleware('throttle:api-write')->group(function () {
            Route::post('payments', [PaymentController::class, 'store'])
                ->middleware('api.can:payments.create')
                ->name('api.staff.payments.store');

            Route::post('lease-schedules/{leaseSchedule}/payments', [LeaseScheduleController::class, 'store'])
                ->middleware('api.can:payments.create')
                ->name('api.staff.lease-schedules.pay');

            // التصحيح بـ payments.edit لا payments.create: قرارٌ قائم في
            // الشاشة (ContractSchedule) ولا يُستحدث له هنا تقسيمٌ مخالف،
            // وإلا اختلف من يملك التصحيح بين الشاشة والتطبيق.
            Route::post('payments/{payment}/reverse', [PaymentController::class, 'reverse'])
                ->middleware('api.can:payments.edit')
                ->name('api.staff.payments.reverse');
        });
    });
});
