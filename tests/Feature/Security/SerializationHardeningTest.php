<?php

namespace Tests\Feature\Security;

use App\Domains\Company\Models\Company;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Tenant\Models\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * المعرّفات المشفَّرة لا تغادر في المخرَج.
 *
 * التشفير في مكانه (CMP-02) يحمي القرص لا المخرَج: cast المشفَّر يفكّ
 * التشفير عند القراءة، فـ toJson يُعيد النص الصريح ويُلغي الحماية من
 * حيث لا يُنتبه.
 *
 * ولا مسار اليوم يُسلسل هذين الموديلين — لا API ولا وظيفة مؤجَّلة ولا
 * استجابة JSON، وقد تُحقّق من ذلك بالبحث قبل الكتابة. فهذا تحصينٌ قبل
 * مرحلة الـ API لا سدٌّ لثغرة قائمة. وقيمته أن الحادث المعتاد — إرجاع
 * الموديل من متحكّم، أو تسجيله في سجل — لم يبقَ ممكناً بالسهو.
 */
class SerializationHardeningTest extends TestCase
{
    use RefreshDatabase;

    // ─── ما يُحجب ────────────────────────────────────

    public function test_the_national_id_is_absent_from_the_output(): void
    {
        $tenant = $this->tenant();

        $this->assertArrayNotHasKey('national_id', $tenant->toArray());
        $this->assertStringNotContainsString('1098234567', $tenant->toJson());
    }

    public function test_the_fingerprint_is_absent_too(): void
    {
        // بصمة HMAC ليست رقم الهوية، لكنها معرّفٌ ثابت لشخص: من جمع
        // حمولتين ربط بينهما، ولو تسرّب APP_KEY صارت كل حمولة قديمة
        // قابلة للفكّ.
        $tenant = $this->tenant();

        $this->assertArrayNotHasKey('national_id_hash', $tenant->toArray());
        $this->assertNotNull($tenant->national_id_hash, 'البصمة مفقودة أصلاً — الاختبار لا يُثبت شيئاً');
        $this->assertStringNotContainsString($tenant->national_id_hash, $tenant->toJson());
    }

    public function test_the_owner_iban_is_absent_from_the_output(): void
    {
        // الآيبان حساب بنكي يُحوَّل إليه المال — أثقل من معرّف
        $lease = $this->lease();

        $this->assertArrayNotHasKey('owner_iban', $lease->toArray());
        $this->assertStringNotContainsString('SA4420000001234567891234', $lease->toJson());
    }

    public function test_a_nested_relation_does_not_leak_it_either(): void
    {
        // الحجب على الموديل لا على نداء واحد: الموديل المتداخل يُسلسل
        // بقواعده هو، وهذا ما يجعل الحجب في الموديل لا في المتحكّم.
        $tenant = $this->tenant();
        $json   = $tenant->contracts()->getParent()->load('contracts')->toJson();

        $this->assertStringNotContainsString('1098234567', $json);

        $lease  = $this->lease();
        $nested = Property::with('leases')->findOrFail($lease->property_id)->toJson();

        $this->assertStringNotContainsString('SA4420000001234567891234', $nested);
    }

    // ─── ما لا يُحجب، وهو مقصود ─────────────────────

    public function test_the_contact_fields_stay_visible_because_the_app_needs_them(): void
    {
        // القائمة أضيق من قائمة المحو في CMP-01 عن قصد: الجوال والبريد
        // يُمحيان عند انقضاء المدة، لكن تطبيق الموظفين يحتاجهما ليتّصل
        // بالمستأجر. حجبهما عن المخرَج يُعطّل الغرض لا يحميه.
        $array = $this->tenant()->toArray();

        foreach (['name', 'mobile', 'email', 'code', 'status'] as $field) {
            $this->assertArrayHasKey($field, $array, "حُجب {$field} وهو مما يحتاجه التطبيق");
        }
    }

    public function test_attribute_access_is_untouched(): void
    {
        // حارس تسلسل لا حارس وصول. والفرق ليس تفصيلاً: تصدير CMP-03
        // يقرأ بـ getAttribute، فلو حجب $hidden القراءة أيضاً لانكسر
        // حقّ صاحب البيانات في نسخة بياناته.
        $tenant = $this->tenant();

        $this->assertSame('1098234567', $tenant->national_id);
        $this->assertSame('1098234567', $tenant->getAttribute('national_id'));
        $this->assertSame('SA4420000001234567891234', $this->lease()->owner_iban);
    }

    public function test_a_deliberate_reveal_still_works(): void
    {
        // makeVisible يبقى متاحاً: الحجب يمنع السهو لا الحاجة المعلنة.
        $tenant = $this->tenant();

        $this->assertArrayHasKey('national_id', $tenant->makeVisible('national_id')->toArray());
    }

    // ─── أن حقّ صاحب البيانات لم ينكسر ──────────────

    public function test_the_data_subject_screen_still_shows_the_identifier(): void
    {
        $tenant = $this->tenant();
        $this->loginAsSuperAdmin();

        \Livewire\Livewire::test(
            \App\Livewire\Tenants\TenantDataSubject::class,
            ['tenant' => $tenant]
        )->assertOk()->assertSee('1098234567');
    }

    public function test_the_data_subject_pdf_still_carries_the_identifier(): void
    {
        $tenant = $this->tenant();
        $this->loginAsSuperAdmin();

        $report = app(\App\Domains\Tenant\Services\DataSubjectService::class)->report($tenant);

        // personal خريطة «التسمية ⇦ القيمة» لا قائمة صفوف
        $this->assertContains('1098234567', $report['personal'], 'سقط المعرّف من نسخة صاحب البيانات');
    }

    // ─── حرس العمود القادم ──────────────────────────

    public function test_every_encrypted_column_in_the_app_is_hidden(): void
    {
        // الاختبارات أعلاه تحمي عمودين. وهذا يحمي الثالث الذي لم يُكتب
        // بعد: من يُضيف cast مشفَّراً غداً ولا يُضيفه إلى $hidden يسقط
        // هنا — بدل أن يُكتشف الأمر في أول استجابة API.
        $unhidden = [];

        foreach ($this->modelsOfTheApp() as $class) {
            $model = new $class();

            $casts  = $model->getCasts();
            $hidden = $model->getHidden();

            foreach ($casts as $field => $cast) {
                if (! str_starts_with((string) $cast, 'encrypted')) {
                    continue;
                }

                if (! in_array($field, $hidden, true)) {
                    $unhidden[] = class_basename($class).'::'.$field;
                }
            }
        }

        $this->assertSame(
            [],
            $unhidden,
            'عمود مشفَّر غير محجوب عن التسلسل — فكّ التشفير عند القراءة يُعيده نصّاً صريحاً في toJson: '
                .implode(', ', $unhidden)
        );
    }

    public function test_the_guard_above_actually_sees_the_encrypted_columns(): void
    {
        // الحرس السابق يمرّ أيضاً لو لم يجد موديلاً واحداً. فنُثبت أنه
        // يرى الأعمدة التي نعرف أنها موجودة.
        $found = [];

        foreach ($this->modelsOfTheApp() as $class) {
            foreach ((new $class())->getCasts() as $field => $cast) {
                if (str_starts_with((string) $cast, 'encrypted')) {
                    $found[] = class_basename($class).'::'.$field;
                }
            }
        }

        $this->assertContains('Tenant::national_id', $found);
        $this->assertContains('PropertyLease::owner_iban', $found);
    }

    /** @return array<int,class-string<Model>> كل موديلات التطبيق */
    private function modelsOfTheApp(): array
    {
        $classes = [];

        foreach (File::allFiles(app_path()) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $class = 'App\\'.str_replace(
                ['/', '.php'],
                ['\\', ''],
                substr($file->getPathname(), strlen(app_path()) + 1)
            );
            $class = str_replace('\\\\', '\\', str_replace('/', '\\', $class));

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);

            if ($reflection->isSubclassOf(Model::class) && ! $reflection->isAbstract()) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    // ─── التهيئة ─────────────────────────────────────

    private function tenant(): Tenant
    {
        return Tenant::firstOrCreate(
            ['code' => 'T-SH'],
            [
                'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
                'national_id' => '1098234567',
            ]
        )->fresh();
    }

    private function lease(): PropertyLease
    {
        $company  = Company::firstOrCreate(['code' => 'C-SH'], ['name' => 'شركة', 'status' => 'active']);
        $property = Property::firstOrCreate(
            ['code' => 'P-SH'],
            [
                'company_id' => $company->id, 'name' => 'عقار',
                'type' => 'residential', 'status' => 'active',
            ]
        );

        return PropertyLease::firstOrCreate(
            ['property_id' => $property->id, 'owner_name' => 'مالك'],
            [
                'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
                'total_amount' => 1000, 'payment_cycle' => 'annually',
                'installments_count' => 1, 'status' => 'active',
                'owner_iban' => 'SA4420000001234567891234',
            ]
        )->fresh();
    }
}
