<?php

namespace Tests\Feature\Reports;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Report\DTOs\ReportFilters;
use App\Domains\Report\Services\IncomeReportService;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * أساس القياس مسمّى صراحةً (DEC-01).
 *
 * الاستحقاق (ما استُحق في الفترة، بـ due_date) والنقدي (ما دخل فعلاً
 * فيها، بـ payment_date) كلاهما مشروع محاسبياً. والخلل لم يكن وجود
 * رقمين بل أن الشاشة تعرض أحدهما باسم «المحصّل» ويعرض التصدير الآخر
 * باسم «الإجمالي المحصّل» — فيقرأ المدير رقمين مختلفين لسؤالٍ واحد
 * ويظنّ أحدهما خطأً في الآخر.
 *
 * قرار المستخدم: الاثنان معروضان، كلٌّ باسمه.
 */
class MeasurementBasisTest extends TestCase
{
    use RefreshDatabase;

    private int $contractId;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04');
        $this->seedContractWithSchedules();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_two_bases_are_both_reported_and_named(): void
    {
        // دفعة في يونيو عن قسطٍ مستحقّ في يناير: النقدي يراها في يونيو،
        // والاستحقاق يراها في يناير. الرقمان صحيحان ومختلفان.
        $january = $this->schedule('2026-01-01');
        $this->pay($january, 1000, on: '2026-06-15');

        $june = app(IncomeReportService::class)->summary(
            new ReportFilters(dateFrom: '2026-06-01', dateTo: '2026-06-30')
        );

        $this->assertArrayHasKey('accrual_collected', $june, 'الاستحقاق غير مسمّى في الملخّص');
        $this->assertArrayHasKey('cash_received', $june, 'النقدي غائب عن الملخّص');

        // في يونيو: لا قسط مستحقّ، فالاستحقاق صفر — والنقد دخل فعلاً
        $this->assertSame(0.0, $june['accrual_collected']);
        $this->assertSame(1000.0, $june['cash_received']);
    }

    public function test_the_accrual_period_sees_the_payment_on_its_due_date(): void
    {
        $january = $this->schedule('2026-01-01');
        $this->pay($january, 1000, on: '2026-06-15');

        $jan = app(IncomeReportService::class)->summary(
            new ReportFilters(dateFrom: '2026-01-01', dateTo: '2026-01-31')
        );

        $this->assertSame(1000.0, $jan['accrual_collected']);
        $this->assertSame(0.0, $jan['cash_received'], 'النقدي رأى دفعةً خارج فترته');
    }

    public function test_the_per_property_accrual_excludes_cancelled_instalments(): void
    {
        // summary يستثني الملغاة (إصلاح FIN-06) و accrualByProperty كان
        // لا يستثنيها — فرقمُ العقار لا يطابق رقم الملخّص لنفس الفترة،
        // وكلاهما معروض في الشاشة نفسها.
        $this->schedule('2026-03-01')->update(['status' => 'cancelled', 'total_amount' => 5000]);

        $filters = new ReportFilters(dateFrom: '2026-01-01', dateTo: '2026-12-31');

        $summary    = app(IncomeReportService::class)->summary($filters);
        $byProperty = app(IncomeReportService::class)->byProperty($filters);

        $this->assertSame(
            $summary['required'],
            round(array_sum(array_column($byProperty, 'required')), 2),
            'مجموع العقارات لا يطابق الملخّص — أحدهما يحتسب أقساطاً ملغاة'
        );
    }

    public function test_the_export_carries_both_bases_with_distinct_headings(): void
    {
        $component = \Livewire\Livewire::test(\App\Livewire\Reports\ReportsDashboard::class)
            ->set('activeTab', 'income');

        $headings = $this->headingsOf($component);

        $accrual = array_filter($headings, fn ($h) => str_contains($h, 'استحقاق'));
        $cash    = array_filter($headings, fn ($h) => str_contains($h, 'نقدي'));

        $this->assertNotEmpty($accrual, 'لا عمود يُسمّي أساس الاستحقاق');
        $this->assertNotEmpty($cash, 'لا عمود يُسمّي الأساس النقدي');
    }

    // ─── التهيئة ─────────────────────────────────────

    private function headingsOf($component): array
    {
        $this->loginAsSuperAdmin();

        $method = new \ReflectionMethod(\App\Livewire\Reports\ReportsDashboard::class, 'buildExportData');
        $method->setAccessible(true);

        return $method->invoke($component->instance())[0];
    }

    private function schedule(string $dueDate): PaymentSchedule
    {
        $schedule = PaymentSchedule::where('contract_id', $this->contractId)
            ->orderBy('due_date')
            ->firstOrFail();

        $schedule->update(['due_date' => $dueDate, 'total_amount' => 1000, 'remaining_amount' => 1000]);

        return $schedule->fresh();
    }

    private function pay(PaymentSchedule $schedule, float $amount, string $on): void
    {
        Payment::create([
            'code'                => 'PAY-'.$on,
            'contract_id'         => $schedule->contract_id,
            'payment_schedule_id' => $schedule->id,
            'tenant_id'           => $schedule->contract->tenant_id,
            'unit_id'             => $schedule->contract->unit_id,
            'property_id'         => $schedule->contract->unit->property_id,
            'amount'              => $amount,
            'payment_date'        => $on,
            'method'              => 'bank_transfer',
            'status'              => 'registered',
        ]);

        $schedule->refreshPaymentStatus();
    }

    private function seedContractWithSchedules(): void
    {
        $company  = Company::create(['code' => 'C-MB', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-MB', 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-MB', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-MB', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);

        $this->contractId = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    '2026-01-01',
            endDate:      '2026-12-31',
            billingCycle: 'monthly',
            totalAmount:  12000,
            vatRate:      0,
        ))->id;
    }
}
