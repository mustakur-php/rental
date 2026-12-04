<?php

namespace Tests\Feature\Payments;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Livewire\Contracts\ContractSchedule;
use App\Livewire\Payments\LeaseSchedulesIndex;
use App\Livewire\Payments\TenantSchedulesIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * مودال الملاحظات ومودال الدفعة مكرّران حرفياً في ثلاثة كومبوننتات لا
 * تختلف إلا في الموديل، وكانا بلا أي اختبار. هذه الاختبارات تُكتب قبل
 * توحيدهما لا بعده: بلا سلوك مثبَّت تكون إعادة الهيكلة قفزةً في الظلام.
 *
 * تُشغَّل الحالات نفسها على الكومبوننتات الثلاثة، فأي انحراف يسقط هنا.
 */
class ScheduleModalsTest extends TestCase
{
    use RefreshDatabase;

    /** كل حالة: [الكومبوننت، الدالة التي تُنشئ قسطاً وتعيده] */
    public static function components(): array
    {
        return [
            'جدول عقد المستأجر'  => [ContractSchedule::class,     'seedTenantSchedule'],
            'دفعات المستأجرين'   => [TenantSchedulesIndex::class,  'seedTenantSchedule'],
            'دفعات الملاك'       => [LeaseSchedulesIndex::class,   'seedOwnerSchedule'],
        ];
    }

    /** يبني الكومبوننت مع ما يحتاجه من معامِلات */
    private function mountFor(string $component, $schedule)
    {
        return $component === ContractSchedule::class
            ? Livewire::test($component, ['contract' => $schedule->contract])
            : Livewire::test($component);
    }

    /**
     * اسم واحد للثلاثة بعد التوحيد. كان TenantSchedulesIndex يسمّيه
     * openPaymentFor بلا سبب، فأي قارئ يظنّ أنه فعل آخر.
     */
    private function openPaymentMethod(string $component): string
    {
        return 'openPaymentModal';
    }

    // ───────────────────── مودال الملاحظات ─────────────────────

    #[DataProvider('components')]
    public function test_opening_the_note_modal_loads_the_existing_note(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();
        $schedule->update(['notes' => 'ملاحظة سابقة']);

        $this->mountFor($component, $schedule)
            ->call('openNoteModal', $schedule->id)
            ->assertSet('showNoteModal', true)
            ->assertSet('noteScheduleId', $schedule->id)
            ->assertSet('noteText', 'ملاحظة سابقة');
    }

    #[DataProvider('components')]
    public function test_opening_the_note_modal_on_an_empty_note_gives_an_empty_box(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $this->mountFor($component, $schedule)
            ->call('openNoteModal', $schedule->id)
            ->assertSet('noteText', '');
    }

    #[DataProvider('components')]
    public function test_a_note_is_saved_trimmed_and_the_modal_closes(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $this->mountFor($component, $schedule)
            ->call('openNoteModal', $schedule->id)
            ->set('noteText', '   تحويل بنكي متأخر   ')
            ->call('saveNote')
            ->assertSet('showNoteModal', false)
            ->assertDispatched('notify');

        $this->assertSame('تحويل بنكي متأخر', $schedule->fresh()->notes);
    }

    #[DataProvider('components')]
    public function test_a_whitespace_only_note_is_stored_as_null_not_as_spaces(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();
        $schedule->update(['notes' => 'شيء قديم']);

        $this->mountFor($component, $schedule)
            ->call('openNoteModal', $schedule->id)
            ->set('noteText', '    ')
            ->call('saveNote');

        $this->assertNull($schedule->fresh()->notes, 'مسح الملاحظة يجب أن يكتب null لا فراغات');
    }

    #[DataProvider('components')]
    public function test_a_note_for_a_missing_schedule_writes_nothing(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();
        $schedule->update(['notes' => 'الأصل']);

        // المعرّف يأتي من حالة الكومبوننت، وهي قابلة للتلاعب من العميل.
        // الضمان المطلوب هو ألّا يُكتب شيء — لا نوع الاستثناء، فـ Livewire
        // يلتقط ModelNotFoundException ويحوّلها إلى استجابة 404.
        try {
            $this->mountFor($component, $schedule)
                ->set('noteScheduleId', 999999)
                ->set('noteText', 'على قسط غير موجود')
                ->call('saveNote');
        } catch (\Throwable) {
            // مقبول: المهم ما بقي في قاعدة البيانات
        }

        $this->assertSame('الأصل', $schedule->fresh()->notes);
        $this->assertSame(
            1,
            $schedule->newQuery()->whereNotNull('notes')->count(),
            'كُتبت ملاحظة على صف آخر'
        );
    }

    #[DataProvider('components')]
    public function test_the_rendered_buttons_wire_to_methods_that_exist(string $component, string $seeder): void
    {
        // القالب يُنادي الدالة بنصّ اسمها. خطأ مطبعي أو إعادة تسمية في
        // الكومبوننت تترك الزر ميتاً بلا خطأ في أي سجل — وهو أسوأ أنواع
        // الكسر لأنه لا يُكتشف إلا من المستخدم.
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $live = $this->mountFor($component, $schedule);

        // نُطابق صيغة النداء كاملةً لا الاسم كسلسلة فرعية: لو اكتفينا
        // بالاسم لمرّ "openPaymentModalX" لأنه يحتويه.
        $rowHtml = $live->html();
        foreach (['openNoteModal(', 'openPaymentModal('] as $call) {
            $this->assertStringContainsString(
                'wire:click="'.$call,
                $rowHtml,
                "زر {$call} غير موجود في الصف — إمّا فُقد أو تغيّر اسمه"
            );
        }

        // أزرار المودال تظهر بعد فتحه فقط
        $modalHtml = $live->call('openNoteModal', $schedule->id)->html();
        $this->assertStringContainsString(
            'wire:click="saveNote"',
            $modalHtml,
            'زر حفظ الملاحظة مفقود أو تغيّر اسمه'
        );

        // النصّ الإرشادي يأتي من خاصية المكوّن المشترك. اسم خاصية خاطئ
        // يسقط للقيمة الافتراضية بصمت، فيُخاطب المالك بصفة «العميل».
        $expected = $component === LeaseSchedulesIndex::class ? 'المالك' : 'العميل';
        $this->assertStringContainsString(
            "متابعة {$expected}",
            $modalHtml,
            'النصّ الإرشادي لا يطابق نوع الجدول — خاصية subject لم تُمرَّر'
        );

        foreach (['openNoteModal', 'openPaymentModal', 'saveNote'] as $method) {
            $this->assertTrue(
                method_exists($component, $method),
                "القالب يُنادي {$method} وهي غير موجودة في الكومبوننت"
            );
        }
    }

    // ───────────────────── مودال الدفعة ─────────────────────

    #[DataProvider('components')]
    public function test_opening_the_payment_modal_prefills_the_remaining_amount(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $result = $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->assertSet('showPaymentModal', true)
            ->assertSet('payingScheduleId', $schedule->id);

        $this->assertEquals(
            (float) $schedule->remaining_amount,
            (float) $result->get('paymentForm.amount'),
            'يجب أن يُعبَّأ المبلغ بالمتبقي'
        );
        $this->assertSame('bank_transfer', $result->get('paymentForm.payment_method'));
        $this->assertSame(now()->toDateString(), $result->get('paymentForm.paid_at'));
        $this->assertSame('', $result->get('paymentForm.reference_number'));
    }

    #[DataProvider('components')]
    public function test_the_reference_number_is_required(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->set('paymentForm.reference_number', '')
            ->call('registerPayment')
            ->assertHasErrors(['paymentForm.reference_number' => 'required']);

        $this->assertEquals(0, (float) $schedule->fresh()->paid_amount);
    }

    #[DataProvider('components')]
    public function test_an_unapproved_payment_method_is_rejected(string $component, string $seeder): void
    {
        // المعتمد اثنان: حوالة بنكية ونقداً (FIN-09). والفحص يلزم هنا لا في
        // الفعل المالي وحده: جدول الملاك يكتب القسط مباشرةً بلا فعلٍ يمرّ
        // به، فقاعدة التحقّق في التريت هي حارسه الوحيد — وقد أثبتت الطفرة
        // ذلك: إرجاعُ القاعدة إلى 'string' لم يُسقط اختباراً واحداً.
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->set('paymentForm.payment_method', 'cheque')
            ->set('paymentForm.reference_number', 'REF-1')
            ->call('registerPayment')
            ->assertHasErrors('paymentForm.payment_method');

        $this->assertEquals(0, (float) $schedule->fresh()->paid_amount, 'كُتبت دفعة بطريقة غير معتمدة');
    }

    #[DataProvider('components')]
    public function test_an_approved_payment_method_passes_the_same_path(string $component, string $seeder): void
    {
        // الطرف الآخر من الحصر: لو منع الحارس المعتمد أيضاً لتعطّل التحصيل
        // كلّه، وهو خطأٌ أسوأ من الذي يُصلحه.
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->set('paymentForm.payment_method', 'cash')
            ->set('paymentForm.reference_number', 'REF-2')
            ->call('registerPayment')
            ->assertHasNoErrors();

        $this->assertGreaterThan(0, (float) $schedule->fresh()->paid_amount);
    }

    #[DataProvider('components')]
    public function test_a_zero_amount_is_rejected(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();

        $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->set('paymentForm.amount', 0)
            ->set('paymentForm.reference_number', 'TRX-1')
            ->call('registerPayment')
            ->assertHasErrors(['paymentForm.amount' => 'min']);

        $this->assertEquals(0, (float) $schedule->fresh()->paid_amount);
    }

    #[DataProvider('components')]
    public function test_more_than_the_remaining_amount_is_rejected(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();
        $over     = (float) $schedule->remaining_amount + 1;

        $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->set('paymentForm.amount', $over)
            ->set('paymentForm.reference_number', 'TRX-OVER')
            ->call('registerPayment')
            ->assertHasErrors(['paymentForm.amount']);

        $this->assertEquals(
            0,
            (float) $schedule->fresh()->paid_amount,
            'سُجّل مبلغ أكبر من المتبقي'
        );
    }

    #[DataProvider('components')]
    public function test_a_valid_payment_is_registered_and_the_modal_closes(string $component, string $seeder): void
    {
        $this->loginAsSuperAdmin();
        $schedule = $this->{$seeder}();
        $full     = (float) $schedule->remaining_amount;

        $this->mountFor($component, $schedule)
            ->call($this->openPaymentMethod($component), $schedule->id)
            ->set('paymentForm.amount', $full)
            ->set('paymentForm.reference_number', 'TRX-FULL')
            ->call('registerPayment')
            ->assertHasNoErrors()
            ->assertSet('showPaymentModal', false)
            ->assertDispatched('notify');

        $fresh = $schedule->fresh();
        $this->assertEquals($full, (float) $fresh->paid_amount);
        $this->assertEquals(0, (float) $fresh->remaining_amount);
        $this->assertSame('paid', $fresh->status instanceof \BackedEnum ? $fresh->status->value : $fresh->status);
    }

    #[DataProvider('components')]
    public function test_registering_a_payment_requires_the_create_permission(string $component, string $seeder): void
    {
        $schedule = $this->{$seeder}();
        $this->loginWithOnlyViewPermissions();

        $this->mountFor($component, $schedule)
            ->set('payingScheduleId', $schedule->id)
            ->set('paymentForm.amount', 1)
            ->set('paymentForm.reference_number', 'TRX-DENIED')
            ->call('registerPayment');

        $this->assertEquals(
            0,
            (float) $schedule->fresh()->paid_amount,
            'سُجّلت دفعة بلا صلاحية payments.create'
        );
    }

    // ───────────────────── الصلاحيات ─────────────────────

    #[DataProvider('components')]
    public function test_saving_a_note_requires_the_edit_permission(string $component, string $seeder): void
    {
        // الملاحظة على القسط حقل مالي يُقرأ في المتابعة والتحصيل: «وعد
        // بالدفع الخميس» أو «حُوّل على الحساب الآخر». وكان saveNote
        // الفعل الوحيد في الجداول الثلاثة بلا حارس، فكل دور يملك
        // payments.view — ومنه viewer و property_manager — يكتب فيه.
        $schedule = $this->{$seeder}();
        $schedule->update(['notes' => 'الأصل']);
        $this->loginWithOnlyViewPermissions();

        $this->mountFor($component, $schedule)
            ->call('openNoteModal', $schedule->id)
            ->set('noteText', 'كتبها من لا يملك الصلاحية')
            ->call('saveNote');

        $this->assertSame(
            'الأصل',
            $schedule->fresh()->notes,
            'حُرّرت ملاحظة مالية بلا صلاحية payments.edit'
        );
    }

    #[DataProvider('components')]
    public function test_the_edit_permission_is_enough_to_save_a_note(string $component, string $seeder): void
    {
        // الوجه الآخر: الحارس يجب أن يسمح بـ payments.edit وحدها، لا
        // أن يشترط صلاحيةً أوسع. بلا هذه الحالة يمرّ حارسٌ مشدود
        // أكثر من اللازم (payments.create مثلاً) ويُعطّل عمل المحاسب.
        $schedule = $this->{$seeder}();
        $this->loginWithPermissions(['payments.view', 'payments.edit', 'contracts.view', 'properties.view']);

        $this->mountFor($component, $schedule)
            ->call('openNoteModal', $schedule->id)
            ->set('noteText', 'وعد بالدفع الخميس')
            ->call('saveNote')
            ->assertSet('showNoteModal', false);

        $this->assertSame('وعد بالدفع الخميس', $schedule->fresh()->notes);
    }

    // ───────────────────── التهيئة ─────────────────────

    /** دور بصلاحيات محدّدة بالاسم، لاختبار طرفَي الحارس */
    private function loginWithPermissions(array $permissions): void
    {
        $this->ensurePermissionsExist();

        $role = \Spatie\Permission\Models\Role::firstOrCreate(
            ['name' => 'scoped_'.md5(implode(',', $permissions)), 'guard_name' => 'web'],
            ['description' => 'دور اختباري']
        );
        $role->syncPermissions($permissions);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $user = \App\Models\User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $this->actingAs($user);
    }

    private function loginWithOnlyViewPermissions(): void
    {
        $this->ensurePermissionsExist();

        $role = \Spatie\Permission\Models\Role::firstOrCreate(
            ['name' => 'viewer_only', 'guard_name' => 'web'],
            ['description' => 'عرض فقط']
        );
        $role->syncPermissions(['payments.view', 'contracts.view', 'properties.view']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $user = \App\Models\User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $this->actingAs($user);
    }

    private function seedTenantSchedule(): PaymentSchedule
    {
        $company  = Company::create(['code' => 'C-SM', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-SM', 'name' => 'عقار',
            'type' => 'residential', 'ownership_type' => 'owned', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-SM', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'rented',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-SM', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);
        $contract = Contract::create([
            'tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'code' => 'CON-SM',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_contract_amount' => 12000, 'vat_rate' => 0, 'vat_amount' => 0,
            'total_with_vat' => 12000, 'payment_cycle' => 'annually',
            'installments_count' => 1, 'status' => 'active',
        ]);

        return PaymentSchedule::create([
            'contract_id' => $contract->id, 'installment_no' => 1,
            'due_date' => now()->addDays(10)->toDateString(),
            'base_amount' => 12000, 'vat_amount' => 0, 'total_amount' => 12000,
            'paid_amount' => 0, 'remaining_amount' => 12000, 'status' => 'pending',
        ]);
    }

    private function seedOwnerSchedule(): PropertyLeaseSchedule
    {
        $company  = Company::create(['code' => 'C-OW', 'name' => 'شركة المالك', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-OW', 'name' => 'عقار مستأجَر',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);
        $lease = PropertyLease::create([
            'property_id' => $property->id, 'owner_name' => 'مالك',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_amount' => 60000, 'vat_rate' => 0, 'vat_amount' => 0,
            'total_with_vat' => 60000, 'payment_cycle' => 'annually',
            'installments_count' => 1, 'status' => 'active',
        ]);

        return PropertyLeaseSchedule::create([
            'property_lease_id' => $lease->id, 'installment_no' => 1,
            'due_date' => now()->addDays(10)->toDateString(),
            'amount' => 60000, 'paid_amount' => 0,
            'remaining_amount' => 60000, 'status' => 'pending',
        ]);
    }
}
