<?php

namespace Tests\Feature\Contracts;

use App\Domains\Company\Models\Company;
use App\Domains\Contract\Actions\CreateContractAction;
use App\Domains\Contract\Data\ContractData;
use App\Domains\Payment\Actions\RegisterPaymentAction;
use App\Domains\Payment\Models\Payment;
use App\Domains\Property\Models\Property;
use App\Domains\Tenant\Models\Tenant;
use App\Domains\Unit\Models\Unit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * أكواد العقود والدفعات تُبنى من طابع زمني بالثانية ولاحق عشوائي،
 * و contracts.code فريد في قاعدة البيانات — فالتصادم خطأ صريح يُفشل
 * العملية على المستخدم، لا تكرار صامت.
 *
 * كان اللاحق random_int(100, 999): عقدان في الثانية نفسها يتصادمان
 * باحتمال 1 من 900. وهذا ليس احتمالاً نظرياً — النمط نفسه في أكواد
 * الدفعات تصادم فعلاً في حزمة اختبارات هذا المشروع.
 *
 * نُثبّت الوقت كي تقع كل الأكواد في الثانية نفسها: بذلك لا يحمي
 * الطابع الزمني شيئاً ويُختبر اللاحق وحده.
 */
class CodeCollisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_contracts_created_within_one_second_get_distinct_codes(): void
    {
        $this->loginAsSuperAdmin();
        Carbon::setTestNow('2026-07-01 12:00:00');

        $company  = Company::create(['code' => 'C-CC', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-CC', 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-CC', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);

        $action = app(CreateContractAction::class);
        $codes  = [];

        // 60 عقداً في الثانية نفسها. مع لاحق من 900 احتمال يكون
        // احتمال وقوع تصادم واحد على الأقل نحو 86%.
        for ($i = 1; $i <= 60; $i++) {
            $unit = Unit::create([
                'property_id' => $property->id, 'code' => "U-CC-{$i}",
                'name' => "وحدة {$i}", 'type' => 'apartment', 'status' => 'vacant',
            ]);

            $codes[] = $action->execute(new ContractData(
                tenantId:     $tenant->id,
                unitId:       $unit->id,
                startDate:    '2026-07-01',
                endDate:      '2027-06-30',
                billingCycle: 'annually',
                totalAmount:  12000,
                vatRate:      0,
            ))->code;
        }

        Carbon::setTestNow();

        $this->assertCount(60, $codes);
        $this->assertSame(
            60,
            count(array_unique($codes)),
            'تكرّر كود عقد — وهو فريد في قاعدة البيانات فالتصادم يُفشل العملية'
        );
    }

    public function test_payments_registered_within_one_second_get_distinct_codes(): void
    {
        $this->loginAsSuperAdmin();

        $company  = Company::create(['code' => 'C-PC', 'name' => 'شركة', 'status' => 'active']);
        $property = Property::create([
            'company_id' => $company->id, 'code' => 'P-PC', 'name' => 'عقار',
            'type' => 'residential', 'status' => 'active',
        ]);
        $tenant = Tenant::create([
            'code' => 'T-PC', 'type' => 'individual', 'name' => 'مستأجر', 'status' => 'active',
        ]);
        $unit = Unit::create([
            'property_id' => $property->id, 'code' => 'U-PC', 'name' => 'وحدة',
            'type' => 'apartment', 'status' => 'vacant',
        ]);

        $contract = app(CreateContractAction::class)->execute(new ContractData(
            tenantId:     $tenant->id,
            unitId:       $unit->id,
            startDate:    '2026-01-01',
            endDate:      '2026-12-31',
            billingCycle: 'monthly',
            totalAmount:  12000,
            vatRate:      0,
        ));

        Carbon::setTestNow('2026-07-01 12:00:00');

        $action    = app(RegisterPaymentAction::class);
        $schedules = $contract->paymentSchedules()->orderBy('installment_no')->get();

        foreach ($schedules as $schedule) {
            $action->execute([
                'payment_schedule_id' => $schedule->id,
                'amount'              => 100,
                'payment_method'      => 'cash',
                'paid_at'             => '2026-07-01',
                'reference_number'    => 'TRX-'.$schedule->id,
            ]);
        }

        Carbon::setTestNow();

        $codes = Payment::pluck('code')->all();

        $this->assertGreaterThan(1, count($codes));
        $this->assertSame(
            count($codes),
            count(array_unique($codes)),
            'تكرّر كود دفعة في الثانية نفسها'
        );
    }
}
