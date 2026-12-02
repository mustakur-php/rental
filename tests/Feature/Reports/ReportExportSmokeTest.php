<?php

namespace Tests\Feature\Reports;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use App\Livewire\Reports\ReportsDashboard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * التصدير يمرّ عبر phpspreadsheet و mPDF، وهما أكثر اعتماديات المشروع عرضةً
 * للكسر عند الترقية — ولا اختبار كان يغطيهما. هذه الاختبارات تُشغّل المسار
 * كاملاً حتى بايتات الملف، بالعربية وبالاتجاه من اليمين، على كل تبويب.
 */
class ReportExportSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->loginAsSuperAdmin();
        $this->seedOneContract();
    }

    public static function tabs(): array
    {
        return [
            'الصافي'    => ['net'],
            'الوارد'    => ['income'],
            'الصادر'    => ['outgoing'],
            'المتأخرات' => ['arrears'],
            'الإشغال'   => ['occupancy'],
            'الصيانة'   => ['maintenance'],
        ];
    }

    /** @dataProvider tabs */
    public function test_excel_export_produces_a_real_workbook(string $tab): void
    {
        $component = Livewire::test(ReportsDashboard::class)->set('activeTab', $tab);
        $response  = $component->instance()->exportExcel();

        $bytes = $this->bodyOf($response);
        $this->assertGreaterThan(1000, strlen($bytes), "تبويب {$tab}: ملف أصغر من أن يكون سليماً");
        // كل ملف xlsx أرشيف ZIP يبدأ بـ PK
        $this->assertSame('PK', substr($bytes, 0, 2), "تبويب {$tab}: ليس ملف xlsx صالحاً");
    }

    /** @dataProvider tabs */
    public function test_pdf_export_produces_a_real_document(string $tab): void
    {
        $component = Livewire::test(ReportsDashboard::class)->set('activeTab', $tab);
        $response  = $component->instance()->exportPdf();

        $bytes = $this->bodyOf($response);
        $this->assertGreaterThan(1000, strlen($bytes), "تبويب {$tab}: ملف أصغر من أن يكون سليماً");
        $this->assertSame('%PDF', substr($bytes, 0, 4), "تبويب {$tab}: ليس ملف PDF صالحاً");
    }

    public function test_the_arabic_font_the_pdf_depends_on_is_present(): void
    {
        // mPDF يُحمّل الخط من storage/fonts — غيابه يُنتج PDF بحروف مفقودة
        $this->assertFileExists(storage_path('fonts/Cairo-Regular.ttf'));
    }

    /** يقرأ جسم الاستجابة سواء أكانت ملفاً ثنائياً أم تدفقاً */
    private function bodyOf($response): string
    {
        if ($response instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse) {
            return (string) file_get_contents($response->getFile()->getPathname());
        }

        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    private function seedOneContract(): void
    {
        $company  = Company::create(['code' => 'C-EXP', 'name' => 'شركة التصدير', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-EXP', 'name' => 'عقار التصدير',
            'type' => 'commercial_complex', 'ownership_type' => 'owned', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-EXP', 'name' => 'وحدة ١',
            'type' => 'office', 'status' => 'rented',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-EXP', 'type' => 'individual', 'name' => 'مستأجر تجريبي', 'status' => 'active',
        ]);
        $contract = Contract::create([
            'tenant_id' => $tenant->id, 'unit_id' => $unit->id, 'code' => 'CON-EXP',
            'start_date' => now()->subMonths(3)->toDateString(),
            'end_date' => now()->addYear()->toDateString(),
            'total_contract_amount' => 24000, 'vat_rate' => 15, 'vat_amount' => 3600,
            'total_with_vat' => 27600, 'payment_cycle' => 'quarterly',
            'installments_count' => 2, 'status' => 'active',
        ]);

        PaymentSchedule::create([
            'contract_id' => $contract->id, 'installment_no' => 1,
            'due_date' => now()->subDays(40)->toDateString(),
            'base_amount' => 12000, 'vat_amount' => 1800, 'total_amount' => 13800,
            'paid_amount' => 3800, 'remaining_amount' => 10000, 'status' => 'overdue',
        ]);
    }
}
