<?php

namespace Tests\Feature\Reports;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Domains\Report\DTOs\ReportFilters;
use App\Domains\Report\Services\ArrearsReportService;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * العقود المؤرشفة في التقارير المالية، معلَّمةً (DEC-02).
 *
 * الأرشفة في هذا النظام إخفاءٌ من الواجهات اليومية لا إلغاءٌ مالي:
 * الدين لا يسقط بأن يُخفى العقد. فالتقارير تضمّه — وهذا ما تفعله
 * اليوم فعلاً، خلافاً لما ظنّه بند التدقيق — لكنها لم تكن تميّزه،
 * فيقرأ المستخدم ديناً على عقدٍ مؤرشف كأنه على عقدٍ قائم.
 *
 * قرار المستخدم: نعم مع علامة. فالاختبار يُثبت الأمرين: الضمّ لا
 * يتغيّر، والعلامة موجودة.
 */
class ArchivedInReportsTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_an_archived_contract_keeps_its_debt_in_the_report(): void
    {
        $contract = $this->overdueContract();

        $before = app(ArrearsReportService::class)->overdue(new ReportFilters());
        $this->assertCount(1, $before);

        $contract->update(['archived_at' => now()]);

        $after = app(ArrearsReportService::class)->overdue(new ReportFilters());

        $this->assertCount(1, $after, 'سقط دينٌ من التقرير بمجرّد أرشفة عقده');
        $this->assertSame($before[0]['remaining'], $after[0]['remaining']);
    }

    public function test_an_archived_contract_row_is_marked(): void
    {
        $contract = $this->overdueContract();
        $contract->update(['archived_at' => now()]);

        $rows = app(ArrearsReportService::class)->overdue(new ReportFilters());

        $this->assertTrue($rows[0]['is_archived'], 'صفٌّ مؤرشف بلا علامة تميّزه');
    }

    public function test_a_live_contract_row_is_not_marked(): void
    {
        $this->overdueContract();

        $rows = app(ArrearsReportService::class)->overdue(new ReportFilters());

        $this->assertFalse($rows[0]['is_archived']);
    }

    public function test_archiving_the_property_marks_the_row_too(): void
    {
        // أرشفة العقار تُؤرشف وحداته وعقوده عملياً، لكن صفّ الدين قد
        // يُقرأ من عقدٍ لم يُمسّ archived_at فيه — فالعلامة تنظر إلى
        // السلسلة كلها لا إلى العقد وحده.
        $this->overdueContract();
        $this->property->update(['archived_at' => now()]);

        $rows = app(ArrearsReportService::class)->overdue(new ReportFilters());

        $this->assertTrue($rows[0]['is_archived']);
    }

    public function test_an_archived_owner_lease_keeps_its_liability_and_is_marked(): void
    {
        $lease = $this->overdueLease();

        $before = app(ArrearsReportService::class)->ownerOverdue(new ReportFilters());
        $this->assertCount(1, $before);
        $this->assertFalse($before[0]['is_archived']);

        $lease->update(['archived_at' => now()]);

        $after = app(ArrearsReportService::class)->ownerOverdue(new ReportFilters());

        $this->assertCount(1, $after, 'سقط التزامٌ من التقرير بمجرّد أرشفة عقد المالك');
        $this->assertTrue($after[0]['is_archived']);
    }

    public function test_the_screen_shows_the_marker(): void
    {
        // علامةٌ في المصفوفة وحدها لا يراها أحد: القرار كان «نعم مع علامة
        // تميّزها» — والتمييز يحدث في الشاشة لا في الخدمة.
        $contract = $this->overdueContract();
        $contract->update(['archived_at' => now()]);

        $this->loginAsSuperAdmin();

        // لا نتحقّق من كلمة «مؤرشف» وحدها: «مؤرشفة» في سطر الإجمالي تحتويها،
        // فيبقى الاختبار أخضر ولو سقطت الشارة. فننظر إلى نصّ الشارة نفسه.
        \Livewire\Livewire::test(\App\Livewire\Reports\ReportsDashboard::class)
            ->set('activeTab', 'arrears')
            ->assertSee('العقد أو وحدته أو عقاره مؤرشف')
            ->assertSee('على عقودٍ مؤرشفة');
    }

    public function test_the_screen_shows_no_marker_for_a_live_contract(): void
    {
        $this->overdueContract();
        $this->loginAsSuperAdmin();

        \Livewire\Livewire::test(\App\Livewire\Reports\ReportsDashboard::class)
            ->set('activeTab', 'arrears')
            ->assertDontSee('مؤرشف');
    }

    public function test_the_export_carries_the_record_status(): void
    {
        $contract = $this->overdueContract();
        $contract->update(['archived_at' => now()]);

        $this->loginAsSuperAdmin();

        $component = \Livewire\Livewire::test(\App\Livewire\Reports\ReportsDashboard::class)
            ->set('activeTab', 'arrears');

        $method = new \ReflectionMethod(\App\Livewire\Reports\ReportsDashboard::class, 'buildExportData');
        $method->setAccessible(true);
        [$headings, $rows] = $method->invoke($component->instance());

        $column = array_search('حالة السجل', $headings, true);
        $this->assertNotFalse($column, 'لا عمود يُبيّن حالة السجل في التصدير');
        $this->assertSame('مؤرشف', $rows[0][$column]);
    }

    public function test_the_aging_buckets_still_count_archived_debt(): void
    {
        $contract = $this->overdueContract();
        $before = app(ArrearsReportService::class)->aging(new ReportFilters())['tenant']['total'];

        $contract->update(['archived_at' => now()]);

        $this->assertSame(
            $before,
            app(ArrearsReportService::class)->aging(new ReportFilters())['tenant']['total'],
            'نقص تقادم الذمم بأرشفة عقد — والدين لم يسقط'
        );
    }

    // ─── التهيئة ─────────────────────────────────────

    private function overdueContract()
    {
        $company = Company::create(['code' => 'C-AR', 'name' => 'شركة', 'status' => 'active']);
        $this->property = Property::create([
            'company_id' => $company->id, 'code' => 'P-AR', 'name' => 'عقار',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $this->property->id, 'code' => 'U-AR', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-AR', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    '2026-01-01',
            endDate:      '2026-12-31',
            billingCycle: 'annually',
            totalAmount:  12000,
            vatRate:      0,
        ));

        PaymentSchedule::where('contract_id', $contract->id)->firstOrFail()->update([
            'status'           => 'overdue',
            'due_date'         => '2026-06-01',
            'total_amount'     => 1000,
            'paid_amount'      => 0,
            'remaining_amount' => 1000,
        ]);

        return $contract;
    }

    private function overdueLease(): PropertyLease
    {
        $company = Company::create(['code' => 'C-OL', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-OL', 'name' => 'عقار مستأجر',
            'type' => 'residential', 'ownership_type' => 'leased', 'status' => 'active',
        ]);

        $lease = PropertyLease::create([
            'property_id' => $property->id, 'owner_name' => 'مالك',
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
            'total_amount' => 120000, 'payment_cycle' => 'annually',
            'installments_count' => 1, 'status' => 'active',
        ]);

        PropertyLeaseSchedule::create([
            'property_lease_id' => $lease->id,
            'installment_no'    => 1,
            'due_date'          => '2026-06-01',
            'amount'            => 5000,
            'paid_amount'       => 0,
            'remaining_amount'  => 5000,
            'status'            => 'overdue',
        ]);

        return $lease;
    }
}
