<?php

namespace Tests\Feature\Reports;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Domains\Report\DTOs\ReportFilters;
use App\Domains\Report\Services\ArrearsReportService;
use App\Domains\Report\Services\IncomeReportService;
use App\Domains\Report\Services\NetReportService;
use App\Domains\Report\Services\OutgoingReportService;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportScopeAndVatTest extends TestCase
{
    use RefreshDatabase;

    // ── FIN-06: الأقساط الملغاة ──────────────────────────────────────
    public function test_cancelled_instalments_are_not_counted_as_required(): void
    {
        $contract = $this->makeContract();

        $this->makeTenantSchedule($contract, 1, 1000, 150, 'pending');
        $this->makeTenantSchedule($contract, 2, 1000, 150, 'cancelled');

        $sum = app(IncomeReportService::class)->summary(new ReportFilters());

        // الملغى لم يُطلَب قط — احتسابه يرفع المطلوب ويخفض نسبة التحصيل
        $this->assertSame(1150.0, $sum['required']);
    }

    // ── FIN-07: فصل الضريبة ──────────────────────────────────────────
    public function test_income_separates_vat_from_revenue(): void
    {
        $contract = $this->makeContract();
        $this->makeTenantSchedule($contract, 1, 1000, 150, 'pending');

        $sum = app(IncomeReportService::class)->summary(new ReportFilters());

        $this->assertSame(1150.0, $sum['required']);
        $this->assertSame(150.0,  $sum['vat']);
        $this->assertSame(1000.0, $sum['net_of_vat'], 'الضريبة ليست إيراداً');
    }

    public function test_outgoing_derives_vat_from_the_lease_rate(): void
    {
        // جدول أقساط الملاك بلا عمود ضريبة: المبلغ شامل لها بنسبة العقد
        $this->makeOwnerSchedule(vatRate: 15, amount: 1150);

        $sum = app(OutgoingReportService::class)->summary(new ReportFilters());

        $this->assertSame(1150.0, $sum['required']);
        $this->assertSame(150.0,  $sum['vat']);
        $this->assertSame(1000.0, $sum['net_of_vat']);
    }

    public function test_a_zero_rated_lease_reports_no_vat(): void
    {
        $this->makeOwnerSchedule(vatRate: 0, amount: 1000);

        $sum = app(OutgoingReportService::class)->summary(new ReportFilters());

        $this->assertSame(0.0, $sum['vat']);
        $this->assertSame(1000.0, $sum['net_of_vat']);
    }

    // ── FIN-05: نطاق الصادر ──────────────────────────────────────────
    public function test_filtering_by_unit_marks_outgoing_as_not_applicable(): void
    {
        $contract = $this->makeContract();
        $this->makeTenantSchedule($contract, 1, 1000, 150, 'pending');
        $this->makeOwnerSchedule(vatRate: 15, amount: 1150);

        $out = app(OutgoingReportService::class)->summary(new ReportFilters(unitId: $contract->unit_id));

        // كان يُرجع صفراً فيصير الفرق = الوارد كاملاً، أي ربح وهمي
        $this->assertFalse($out['applies']);
        $this->assertNull($out['required']);
    }

    public function test_net_is_undefined_when_outgoing_does_not_apply(): void
    {
        $contract = $this->makeContract();
        $this->makeTenantSchedule($contract, 1, 1000, 150, 'pending');
        $this->makeOwnerSchedule(vatRate: 15, amount: 1150);

        $net = app(NetReportService::class)->summary(new ReportFilters(unitId: $contract->unit_id));

        $this->assertFalse($net['outgoing_applies']);
        $this->assertNull($net['net_required'], 'الفرق صار رقماً رغم غياب الصادر');
        $this->assertNull($net['net_margin']);
    }

    public function test_net_margin_is_measured_after_vat_on_both_sides(): void
    {
        $contract = $this->makeContract();
        $this->makeTenantSchedule($contract, 1, 2000, 300, 'pending');   // 2300 شامل
        $this->makeOwnerSchedule(vatRate: 15, amount: 1150);             // 1000 بدون

        $net = app(NetReportService::class)->summary(new ReportFilters());

        $this->assertSame(1000.0, $net['net_of_vat']);                   // 2000 − 1000
        $this->assertSame(50.0,   $net['net_margin']);                   // 1000 / 2000
    }

    // ── FIN-04: فلاتر متأخرات الملاك ─────────────────────────────────
    public function test_date_filters_now_reach_owner_arrears(): void
    {
        $this->makeOwnerSchedule(vatRate: 0, amount: 5000,
            due: now()->subDays(200), status: 'overdue', remaining: 5000);

        $svc = app(ArrearsReportService::class);

        $all = $svc->aging(new ReportFilters());
        $this->assertGreaterThan(0, $all['owner']['total']);

        // نافذة لا تشمل تاريخ الاستحقاق — كانت تُتجاهَل على جانب الملاك وحده
        $narrow = $svc->aging(new ReportFilters(
            dateFrom: now()->subDays(10)->toDateString(),
            dateTo:   now()->toDateString(),
        ));
        $this->assertSame(0.0, $narrow['owner']['total']);
    }

    public function test_owner_arrears_are_flagged_not_applicable_under_a_unit_filter(): void
    {
        $contract = $this->makeContract();
        $this->makeOwnerSchedule(vatRate: 0, amount: 5000,
            due: now()->subDays(200), status: 'overdue', remaining: 5000);

        $aging = app(ArrearsReportService::class)->aging(new ReportFilters(unitId: $contract->unit_id));

        $this->assertFalse($aging['owner_applies'], 'صفر بلا تمييز يُقرأ كـ«لا مستحقات»');
        $this->assertTrue($aging['tenant'] !== null);
    }

    // ── مساعدات ──────────────────────────────────────────────────────
    private function makeContract(): Contract
    {
        $company  = Company::create(['code' => 'C-RS', 'name' => 'RS Co', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-RS', 'name' => 'RS Property',
            'type' => 'commercial_complex', 'ownership_type' => 'owned', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-RS', 'name' => 'RS Unit',
            'type' => 'office', 'status' => 'rented',
        ]);
        $tenant = Tenant::create(['code' => 'T-RS', 'type' => 'individual', 'name' => 'RS Tenant', 'status' => 'active']);

        return Contract::create([
            'tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'code' => 'CON-RS',
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_contract_amount' => 12000, 'vat_rate' => 15, 'vat_amount' => 1800,
            'total_with_vat' => 13800, 'payment_cycle' => 'monthly',
            'installments_count' => 2, 'status' => 'active',
        ]);
    }

    private function makeTenantSchedule(Contract $c, int $no, float $base, float $vat, string $status): PaymentSchedule
    {
        return PaymentSchedule::create([
            'contract_id' => $c->id, 'installment_no' => $no,
            'due_date' => now()->addDays($no * 10)->toDateString(),
            'base_amount' => $base, 'vat_amount' => $vat, 'total_amount' => $base + $vat,
            'paid_amount' => 0, 'remaining_amount' => $status === 'cancelled' ? 0 : $base + $vat,
            'status' => $status,
        ]);
    }

    private function makeOwnerSchedule(
        float $vatRate, float $amount,
        ?\DateTimeInterface $due = null, string $status = 'pending', float $remaining = null,
    ): PropertyLeaseSchedule {
        $company  = Company::create(['code' => 'C-O'.random_int(100, 999), 'name' => 'O Co', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-O'.random_int(100, 999), 'name' => 'O Property',
            'type' => 'commercial_complex', 'ownership_type' => 'leased', 'status' => 'active',
        ]);
        $lease = PropertyLease::create([
            'property_id' => $property->id, 'owner_name' => 'Owner',
            'start_date' => now()->subYear()->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_amount' => $amount, 'vat_rate' => $vatRate, 'vat_amount' => 0,
            'total_with_vat' => $amount, 'payment_cycle' => 'annually',
            'installments_count' => 1, 'status' => 'active',
        ]);

        return PropertyLeaseSchedule::create([
            'property_lease_id' => $lease->id, 'installment_no' => 1,
            'due_date' => ($due ?? now()->addDays(20))->format('Y-m-d'),
            'amount' => $amount, 'paid_amount' => 0,
            'remaining_amount' => $remaining ?? $amount, 'status' => $status,
        ]);
    }
}
