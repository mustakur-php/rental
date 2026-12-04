<?php

namespace App\Domains\Report\Services;

use App\Domains\Report\DTOs\ReportFilters;
use App\Domains\Payment\Models\Payment;
use App\Domains\Payment\Models\PaymentSchedule;
use App\Domains\Property\Models\Property;
use App\Enums\PaymentScheduleStatus;
use App\Enums\PaymentStatus;

class IncomeReportService
{
    /**
     * ملخّص الوارد بالأساسين، كلٌّ مسمّى (DEC-01).
     *
     * الاستحقاق يقيس ما استُحق في الفترة بـ due_date وكم حُصِّل منه،
     * والنقدي يقيس ما دخل الحساب فعلاً فيها بـ payment_date. الرقمان
     * مشروعان محاسبياً ومختلفان: دفعةٌ في يونيو عن قسط يناير يراها
     * النقدي في يونيو ويراها الاستحقاق في يناير.
     *
     * والخلل لم يكن وجودهما بل أن الشاشة كانت تعرض الاستحقاق باسم
     * «المحصّل» ويعرض التصدير النقديَّ باسم «الإجمالي المحصّل» — فيقرأ
     * المدير رقمين لسؤالٍ واحد ويظنّ أحدهما خطأً.
     */
    public function summary(ReportFilters $filters): array
    {
        $scheduleQuery = PaymentSchedule::query();
        app(ReportQueryService::class)->applyScheduleFilters($scheduleQuery, $filters);

        $required  = (float) (clone $scheduleQuery)->sum('total_amount');
        $collected = (float) (clone $scheduleQuery)->sum('paid_amount');
        $vat       = (float) (clone $scheduleQuery)->sum('vat_amount');
        $remaining = max($required - $collected, 0);

        return [
            // ── أساس الاستحقاق ──────────────────────────
            'required'          => round($required, 2),
            'accrual_collected' => round($collected, 2),
            'remaining'         => round($remaining, 2),

            // ── الأساس النقدي ───────────────────────────
            'cash_received'     => round($this->cashReceived($filters), 2),

            // الضريبة محصَّلة لصالح هيئة الزكاة والضريبة لا إيراداً للشركة،
            // فإجمالي شامل لها يبالغ في الإيراد وفي الهامش المحسوب عليه.
            'vat'               => round($vat, 2),
            'net_of_vat'        => round($required - $vat, 2),

            // نسبة التحصيل على أساس الاستحقاق وحده: قسمة نقدِ الفترة على
            // مستحقّها تتجاوز 100% متى دخل نقدٌ عن فترةٍ سابقة.
            'collection_rate'   => $required > 0 ? round(($collected / $required) * 100, 2) : 0,
        ];
    }

    /**
     * ما دخل فعلاً في الفترة: الدفعات بتاريخ سدادها.
     *
     * القيود المعاكسة (FIN-08) مبالغها سالبة وحالتها reversal، فحصرُ
     * الحالة على registered يُخرجها ويُخرج أصلها المُصحَّح معها — وهو
     * الصواب: دفعةٌ صُحِّحت لم تدخل الحساب.
     */
    private function cashReceived(ReportFilters $filters): float
    {
        return (float) Payment::query()
            ->where('status', PaymentStatus::Registered->value)
            ->when($filters->dateFrom, fn ($q) => $q->whereDate('payment_date', '>=', $filters->dateFrom))
            ->when($filters->dateTo, fn ($q) => $q->whereDate('payment_date', '<=', $filters->dateTo))
            ->when($filters->propertyId, fn ($q) => $q->where('property_id', $filters->propertyId))
            ->when($filters->unitId, fn ($q) => $q->where('unit_id', $filters->unitId))
            ->when($filters->tenantId, fn ($q) => $q->where('tenant_id', $filters->tenantId))
            ->sum('amount');
    }

    public function byProperty(ReportFilters $filters): array
    {
        $accrual = $this->accrualByProperty($filters);

        return Property::query()
            ->when($filters->propertyId, fn ($q) => $q->where('id', $filters->propertyId))
            ->when($filters->unitId, fn ($q) => $q->whereHas('units', fn ($q) => $q->where('id', $filters->unitId)))
            ->withSum([
                'payments as paid_total' => fn ($q) => $q
                    ->where('status', PaymentStatus::Registered->value)
                    ->when($filters->dateFrom, fn ($q) => $q->whereDate('payment_date', '>=', $filters->dateFrom))
                    ->when($filters->dateTo,   fn ($q) => $q->whereDate('payment_date', '<=', $filters->dateTo))
                    ->when($filters->unitId, fn ($q) => $q->where('unit_id', $filters->unitId)),
            ], 'amount')
            ->withCount([
                'units' => fn ($q) => $q->when($filters->unitId, fn ($q) => $q->where('id', $filters->unitId)),
            ])
            ->get()
            ->map(function ($property) use ($accrual) {
                $row = $accrual->get($property->id);

                return [
                    'property_id'   => $property->id,
                    'property_name' => $property->name,
                    'units_count'   => $property->units_count,

                    // أساس نقدي: ما دخل فعلاً في الفترة (payments.payment_date)
                    'paid_total'    => round((float) $property->paid_total, 2),

                    // أساس استحقاق: ما استُحق في الفترة وكم حُصِّل منه (due_date).
                    // الصافي يُحسب من هذه لا من paid_total، لأن جانب الملاك لا
                    // يملك سجل دفعات بتواريخ فلا يمكن قياسه نقدياً أصلاً.
                    'required'      => round((float) ($row->required ?? 0), 2),
                    'collected'     => round((float) ($row->collected ?? 0), 2),
                ];
            })
            ->toArray();
    }

    /**
     * مجاميع الاستحقاق لكل العقارات في استعلام واحد مجمَّع.
     *
     * مفصولة عن paid_total عمداً: ذاك يقيس النقد الوارد في الفترة، وهذه تقيس
     * ما استُحق فيها. الرقمان مشروعان لكنهما ليسا الشيء نفسه، ولا يصح طرح
     * أحدهما من رقم مقيس بالأساس الآخر.
     */
    private function accrualByProperty(ReportFilters $filters)
    {
        return PaymentSchedule::query()
            ->join('contracts', 'contracts.id', '=', 'payment_schedules.contract_id')
            ->join('units', 'units.id', '=', 'contracts.unit_id')
            // الملغاة تُستثنى كما يستثنيها applyScheduleFilters (إصلاح
            // FIN-06). بدونها لا يطابق مجموع العقارات رقمَ الملخّص لنفس
            // الفترة، والرقمان معروضان في الشاشة نفسها.
            ->where('payment_schedules.status', '!=', PaymentScheduleStatus::Cancelled->value)
            ->when($filters->dateFrom, fn ($q) => $q->whereDate('payment_schedules.due_date', '>=', $filters->dateFrom))
            ->when($filters->dateTo,   fn ($q) => $q->whereDate('payment_schedules.due_date', '<=', $filters->dateTo))
            ->when($filters->propertyId, fn ($q) => $q->where('units.property_id', $filters->propertyId))
            ->when($filters->unitId,     fn ($q) => $q->where('contracts.unit_id', $filters->unitId))
            ->when($filters->tenantId,   fn ($q) => $q->where('contracts.tenant_id', $filters->tenantId))
            ->groupBy('units.property_id')
            ->selectRaw('units.property_id as property_id')
            ->selectRaw('SUM(payment_schedules.total_amount) as required')
            ->selectRaw('SUM(payment_schedules.paid_amount) as collected')
            ->get()
            ->keyBy('property_id');
    }
}
