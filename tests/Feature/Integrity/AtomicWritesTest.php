<?php

namespace Tests\Feature\Integrity;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Livewire\Contracts\ContractIndex;
use App\Livewire\Properties\PropertyIndex;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AtomicWritesTest extends TestCase
{
    use RefreshDatabase;

    public function test_terminating_a_contract_writes_all_three_tables_together(): void
    {
        $this->loginAsSuperAdmin();
        [$contract, $unit] = $this->makeActiveContract();

        Livewire::test(ContractIndex::class)
            ->call('openTerminateModal', $contract->id)
            ->set('terminateForm.date', now()->toDateString())
            ->set('terminateForm.reason', 'إنهاء مبكر')
            ->call('terminateContract')
            ->assertHasNoErrors();

        $this->assertNotSame('active', $contract->fresh()->status->value);
        $this->assertSame('vacant', $unit->fresh()->status->value, 'لم تُحرَّر الوحدة');
        $this->assertSame(0, $contract->paymentSchedules()
            ->where('due_date', '>', now()->toDateString())
            ->where('status', '!=', 'cancelled')->count(), 'بقيت أقساط مستقبلية حيّة');
    }

    public function test_a_failure_while_terminating_leaves_nothing_behind(): void
    {
        $this->loginAsSuperAdmin();
        [$contract, $unit] = $this->makeActiveContract();

        // نُجبر الفشل بعد الكتابة الأولى داخل المعاملة
        DB::listen(function ($q) {
            if (str_contains($q->sql, 'update "units"') || str_contains($q->sql, 'update `units`')) {
                throw new \RuntimeException('انقطاع محاكى');
            }
        });

        try {
            Livewire::test(ContractIndex::class)
                ->call('openTerminateModal', $contract->id)
                ->set('terminateForm.date', now()->toDateString())
                ->set('terminateForm.reason', 'إنهاء مبكر')
                ->call('terminateContract');
        } catch (\Throwable) {
            // متوقع
        }

        // بلا معاملة كان العقد سيبقى منتهياً والوحدة مؤجّرة
        $this->assertSame('active', $contract->fresh()->status->value, 'لم تُلغَ كتابة العقد');
        $this->assertSame('rented', $unit->fresh()->status->value, 'تغيّرت حالة الوحدة رغم فشل العملية');
    }

    public function test_creating_a_leased_property_is_one_unit_of_work(): void
    {
        $this->loginAsSuperAdmin();
        $company = Company::create(['code' => 'C-ATOM', 'name' => 'Atomic Co', 'status' => 'active']);

        Livewire::test(PropertyIndex::class)
            ->set('form.company_id', $company->id)
            ->set('form.code', 'P-ATOM')
            ->set('form.name', 'Atomic Property')
            ->set('form.type', 'commercial_complex')
            ->set('form.ownership_type', 'leased')
            ->set('form.status', 'active')
            ->set('form.owner_name', 'Owner')
            ->set('form.lease_start_date', '2026-01-01')
            ->set('form.lease_end_date', '2026-12-31')
            ->set('form.lease_annual_rent', 120000)
            ->set('form.lease_payment_cycle', 'quarterly')
            ->call('createProperty')
            ->assertHasNoErrors();

        $property = Property::where('code', 'P-ATOM')->firstOrFail();

        // عقار بلا عقد، أو عقد بلا جدولة، يعني أن المعاملة لم تُغطِّ الكتابات كلها
        $this->assertNotNull($property->activeLease, 'أُنشئ العقار بلا عقد مالك');
        $this->assertGreaterThan(0, $property->activeLease->schedules()->count(), 'أُنشئ العقد بلا جدولة');
    }

    public function test_recording_an_owner_payment_leaves_an_audit_trail(): void
    {
        $schedule = $this->makeOwnerSchedule();

        $schedule->update([
            'paid_amount'      => 5000,
            'remaining_amount' => 55000,
            'status'           => 'partial',
            'reference_number' => 'TRX-991',
        ]);

        $log = Activity::where('subject_type', PropertyLeaseSchedule::class)
            ->where('subject_id', $schedule->id)->latest('id')->first();

        $this->assertNotNull($log, 'دفعة مالك بلا أثر تدقيقي');
        $this->assertSame('دفعات الملاك', $log->log_name);
        $this->assertSame(5000.0, (float) data_get($log->properties, 'attributes.paid_amount'));
        $this->assertSame('TRX-991', data_get($log->properties, 'attributes.reference_number'));
    }

    public function test_generating_schedules_does_not_flood_the_log(): void
    {
        $lease = $this->makeOwnerSchedule()->lease;

        $before = Activity::where('subject_type', PropertyLeaseSchedule::class)->count();

        for ($i = 2; $i <= 13; $i++) {
            PropertyLeaseSchedule::create([
                'property_lease_id' => $lease->id,
                'installment_no'    => $i,
                'due_date'          => now()->addMonths($i)->toDateString(),
                'amount'            => 5000,
                'paid_amount'       => 0,
                'remaining_amount'  => 5000,
                'status'            => 'pending',
            ]);
        }

        // الإنشاء لا يُسجَّل: الإشارة المطلوبة هي تسجيل الدفع لا توليد الجدولة
        $this->assertSame($before, Activity::where('subject_type', PropertyLeaseSchedule::class)->count());
    }

    public function test_tenant_schedule_payment_is_logged_too(): void
    {
        $this->loginAsSuperAdmin();
        [$contract] = $this->makeActiveContract();
        $schedule = $contract->paymentSchedules()->first();

        $schedule->update(['paid_amount' => 100, 'remaining_amount' => 900, 'status' => 'partial']);

        $this->assertNotNull(
            Activity::where('subject_type', PaymentSchedule::class)->where('subject_id', $schedule->id)->first(),
            'قسط مستأجر بلا أثر تدقيقي'
        );
    }

    private function makeActiveContract(): array
    {
        $company  = Company::create(['code' => 'C-T', 'name' => 'T Co', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-T', 'name' => 'T Property',
            'type' => 'residential', 'ownership_type' => 'owned', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-T', 'name' => 'T Unit',
            'type' => 'apartment', 'status' => 'rented',
        ]);
        $tenant = Tenant::create(['code' => 'TEN-T', 'type' => 'individual', 'name' => 'T Tenant', 'status' => 'active']);

        $contract = Contract::create([
            'tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'code' => 'CON-T',
            'start_date' => now()->subMonth()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_contract_amount' => 12000, 'vat_rate' => 0, 'vat_amount' => 0,
            'total_with_vat' => 12000, 'payment_cycle' => 'monthly',
            'installments_count' => 2, 'status' => 'active',
        ]);

        foreach ([1 => now()->addMonths(2), 2 => now()->addMonths(3)] as $no => $due) {
            PaymentSchedule::create([
                'contract_id' => $contract->id, 'installment_no' => $no,
                'due_date' => $due->toDateString(), 'base_amount' => 1000,
                'vat_amount' => 0, 'total_amount' => 1000,
                'paid_amount' => 0, 'remaining_amount' => 1000, 'status' => 'pending',
            ]);
        }

        return [$contract, $unit];
    }

    private function makeOwnerSchedule(): PropertyLeaseSchedule
    {
        $company  = Company::create(['code' => 'C-O', 'name' => 'O Co', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-O', 'name' => 'O Property',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);
        $lease = PropertyLease::create([
            'property_id' => $property->id, 'owner_name' => 'Owner',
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
