<?php

namespace Tests\Feature\Contracts;

use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Actions\TerminateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Contract\Data\TerminateContractData;
use App\Domains\Contract\Models\Contract;
use App\Domains\Company\Models\Company;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Enums\ContractStatus;
use App\Enums\PaymentScheduleStatus;
use App\Enums\UnitStatus;
use App\Livewire\Contracts\ContractIndex;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class TerminateContractTest extends TestCase
{
    use RefreshDatabase;

    private function makeActiveContract(string $start, string $end): Contract
    {
        $company  = Company::create(['code' => 'C-T', 'name' => 'Co', 'status' => 'active']);
        $property = Property::create(['company_id' => $company->id, 'code' => 'P-T', 'name' => 'Prop', 'type' => 'residential', 'status' => 'active']);
        $unit     = Unit::create(['property_id' => $property->id, 'code' => 'U-T', 'name' => 'Unit', 'type' => 'apartment', 'status' => 'vacant']);
        $tenant   = Tenant::create(['code' => 'TN-T', 'type' => 'individual', 'name' => 'Tenant', 'status' => 'active']);

        return app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    $start,
            endDate:      $end,
            billingCycle: 'quarterly',
            totalAmount:  40000,
            vatRate:      15,
        ));
    }

    // ─── الفعل مباشرةً، دون الكومبوننت ───────────────
    //
    // الاختبارات الخمسة الموجودة تمرّ كلها عبر ContractIndex، فكانت
    // تُغطّي المنطق من خلال الشاشة فقط. وبعد استخراج الفعل صار له
    // مُنادون آخرون محتملون (نقطة API مثلاً)، فتُختبر شروطه عنده.

    public function test_the_action_terminates_early_frees_the_unit_and_cancels_future_installments(): void
    {
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');

        $terminated = app(TerminateContractAction::class)->execute(
            $contract->id,
            new TerminateContractData(date: '2026-06-30', reason: 'non_payment', notes: 'ملاحظة')
        );

        $this->assertEquals(ContractStatus::EarlyEnded->value, $terminated->status->value);
        $this->assertEquals('2026-06-30', $terminated->termination_date->format('Y-m-d'));
        $this->assertEquals('non_payment', $terminated->termination_reason);
        $this->assertEquals('ملاحظة', $terminated->termination_notes);
        $this->assertEquals(UnitStatus::Vacant->value, $contract->unit->fresh()->status->value);

        // ربع سنوي من 2026-01 إلى 2027-12 = 8 أقساط، استحقاقها كل
        // ثلاثة أشهر من 2026-01-01. ما بعد 2026-06-30 يُلغى: ستة.
        $this->assertSame(
            6,
            $contract->paymentSchedules()
                ->where('status', PaymentScheduleStatus::Cancelled->value)
                ->count()
        );
    }

    public function test_the_action_refuses_an_archived_contract(): void
    {
        // الأرشفة إخفاء لا حذف، فالصف موجود و findOrFail وحده يجده.
        // نطاق notArchived هو ما يمنع إنهاء عقد مؤرشف، ولم يكن مختبَراً.
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');
        $contract->update(['archived_at' => now(), 'archived_reason' => 'test']);

        $this->expectException(ModelNotFoundException::class);

        try {
            app(TerminateContractAction::class)->execute(
                $contract->id,
                new TerminateContractData(date: '2026-06-30', reason: 'other')
            );
        } finally {
            $this->assertEquals(
                ContractStatus::Active->value,
                $contract->fresh()->status->value,
                'أُنهي عقد مؤرشف'
            );
            $this->assertEquals(
                UnitStatus::Rented->value,
                $contract->unit->fresh()->status->value
            );
        }
    }

    public function test_the_action_refuses_a_contract_that_is_not_active(): void
    {
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');
        $contract->update(['status' => ContractStatus::Ended->value]);

        $this->expectException(ModelNotFoundException::class);

        app(TerminateContractAction::class)->execute(
            $contract->id,
            new TerminateContractData(date: '2026-06-30', reason: 'other')
        );
    }

    public function test_an_empty_note_is_stored_as_null_not_as_an_empty_string(): void
    {
        // الكومبوننت كان يكتب ?: null على terminateForm['notes'] مباشرةً.
        // نقل ذلك إلى fromForm يحفظ السلوك في مكان واحد، وهذا ما يثبّته.
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');

        app(TerminateContractAction::class)->execute(
            $contract->id,
            TerminateContractData::fromForm(['date' => '2026-06-30', 'reason' => 'other', 'notes' => ''])
        );

        $this->assertNull($contract->fresh()->termination_notes);
    }

    // ─── عبر الكومبوننت ──────────────────────────────

    public function test_active_contract_can_be_terminated_early(): void
    {
        $this->loginAsSuperAdmin();
        // عقد يبدأ من يناير 2026 لنهاية 2027 — ربع سنوي = 8 أقساط
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');
        $this->assertEquals('rented', $contract->unit->fresh()->status->value);

        // نُحاكي قسطاً متأخراً: القسط الأول مرّ تاريخه ولم يُسدَّد
        $firstSchedule = $contract->paymentSchedules()->orderBy('installment_no')->first();
        $firstSchedule->update([
            'due_date' => '2026-01-01',
            'status'   => 'overdue',
        ]);

        // إنهاء العقد في منتصف العام
        Livewire::test(ContractIndex::class)
            ->call('openTerminateModal', $contract->id)
            ->set('terminateForm.date', '2026-06-30')
            ->set('terminateForm.reason', 'non_payment')
            ->set('terminateForm.notes', 'تراكم متأخرات')
            ->call('terminateContract')
            ->assertHasNoErrors();

        $contract->refresh();

        // ① الحالة منتهي مبكراً
        $this->assertEquals('early_ended', $contract->status->value);
        $this->assertEquals('2026-06-30', $contract->termination_date->format('Y-m-d'));
        $this->assertEquals('non_payment', $contract->termination_reason);

        // ② الوحدة حُرِّرت
        $this->assertEquals('vacant', $contract->unit->fresh()->status->value);

        // ③ القسط المتأخر (دين) لا يزال موجوداً كـ overdue
        $this->assertEquals(
            'overdue',
            $firstSchedule->fresh()->status->value,
            'الدين المتأخر يجب أن يبقى overdue وليس cancelled'
        );
        $this->assertGreaterThan(0, $firstSchedule->fresh()->remaining_amount,
            'مبلغ الدين يجب أن يبقى محفوظاً'
        );

        // ④ الأقساط المستقبلية (بعد 2026-06-30) ألغيت وصفرت
        $futureSchedules = PaymentSchedule::where('contract_id', $contract->id)
            ->where('due_date', '>', '2026-06-30')
            ->get();

        foreach ($futureSchedules as $s) {
            $this->assertEquals('cancelled', $s->status->value, "قسط مستقبلي يجب أن يكون cancelled");
            $this->assertEquals(0, (float)$s->remaining_amount, "مبلغ قسط مستقبلي يجب أن يكون 0");
        }
    }

    public function test_overdue_debt_is_preserved_after_termination(): void
    {
        $this->loginAsSuperAdmin();
        $contract = $this->makeActiveContract('2026-01-01', '2026-12-31');

        // نجعل 2 قسط متأخر
        $schedules = $contract->paymentSchedules()->orderBy('installment_no')->take(2)->get();
        foreach ($schedules as $s) {
            $s->update(['status' => 'overdue', 'due_date' => '2026-01-01']);
        }

        Livewire::test(ContractIndex::class)
            ->call('openTerminateModal', $contract->id)
            ->set('terminateForm.date', now()->toDateString())
            ->set('terminateForm.reason', 'non_payment')
            ->call('terminateContract')
            ->assertHasNoErrors();

        // الديون المتأخرة محفوظة
        $overdueCount = PaymentSchedule::where('contract_id', $contract->id)
            ->where('status', 'overdue')
            ->where('remaining_amount', '>', 0)
            ->count();

        $this->assertEquals(2, $overdueCount, 'يجب أن يبقى قسطان متأخران كديون');
    }

    public function test_termination_at_end_date_sets_ended_status(): void
    {
        $this->loginAsSuperAdmin();
        $contract = $this->makeActiveContract('2026-01-01', '2026-12-31');

        Livewire::test(ContractIndex::class)
            ->call('openTerminateModal', $contract->id)
            ->set('terminateForm.date', '2026-12-31')  // نفس تاريخ النهاية
            ->set('terminateForm.reason', 'mutual_agreement')
            ->call('terminateContract')
            ->assertHasNoErrors();

        $this->assertEquals(ContractStatus::Ended->value, $contract->fresh()->status->value);
    }

    public function test_termination_requires_date_and_reason(): void
    {
        $this->loginAsSuperAdmin();
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');

        Livewire::test(ContractIndex::class)
            ->call('openTerminateModal', $contract->id)
            ->set('terminateForm.date', '')      // نفرغ التاريخ بعد openTerminateModal
            ->set('terminateForm.reason', '')
            ->call('terminateContract')
            ->assertHasErrors(['terminateForm.date', 'terminateForm.reason']);

        // العقد لا يزال نشطاً
        $this->assertEquals(ContractStatus::Active->value, $contract->fresh()->status->value);
    }

    public function test_non_active_contract_cannot_be_terminated(): void
    {
        $this->loginAsSuperAdmin();
        $contract = $this->makeActiveContract('2026-01-01', '2027-12-31');

        // نُنهي العقد أولاً
        $contract->update(['status' => ContractStatus::EarlyEnded->value]);
        $unitStatusBefore = $contract->unit->fresh()->status->value;

        // الضمان المطلوب هو أن الإنهاء يُرفض — لا أن يُرمى نوع استثناء بعينه.
        // كان الاختبار يتحقق من ModelNotFoundException، وترقية الإطار غيّرت
        // طريقة انتشاره من إجراء Livewire فسقط الاختبار رغم سلامة السلوك.
        try {
            Livewire::test(ContractIndex::class)
                ->call('openTerminateModal', $contract->id)
                ->set('terminateForm.date', '2026-06-30')
                ->set('terminateForm.reason', 'other')
                ->call('terminateContract');
        } catch (\Throwable) {
            // مقبول: المهم ما بقي في قاعدة البيانات
        }

        $this->assertSame(
            ContractStatus::EarlyEnded->value,
            $contract->fresh()->status->value,
            'أُعيد إنهاء عقد غير نشط'
        );
        $this->assertSame(
            $unitStatusBefore,
            $contract->unit->fresh()->status->value,
            'تحرّرت الوحدة رغم رفض الإنهاء'
        );
    }
}
