<?php

namespace App\Domains\Report\Services;

use App\Domains\Property\Models\PropertyLease;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Domains\Report\DTOs\ReportFilters;

class OutgoingReportService
{
    /**
     * ملخص الدفعات الصادرة للملاك
     */
    /**
     * التزام المالك على مستوى العقار. الفلترة بوحدة أو بمستأجر لا تُنتج صفراً
     * بل لا تُنتج جواباً — وكان `whereRaw('1 = 0')` يُرجع صفراً فيصير "الفرق"
     * مساوياً للوارد كاملاً، أي ربحاً وهمياً.
     */
    public function scopeApplies(ReportFilters $filters): bool
    {
        return ! $filters->unitId && ! $filters->tenantId;
    }

    public function summary(ReportFilters $filters): array
    {
        if (! $this->scopeApplies($filters)) {
            return [
                'applies'      => false,
                'required'     => null, 'paid' => null, 'remaining' => null,
                'overdue'      => null, 'vat'  => null, 'net_of_vat' => null,
                'payment_rate' => null,
            ];
        }

        // الأعمدة مُصرَّح بجدولها: vatPortion يضمّ property_leases، وفيه
        // عمودا status و id بنفس الاسم.
        $query = PropertyLeaseSchedule::query()
            ->where('property_lease_schedules.status', '!=', 'cancelled')
            ->when($filters->dateFrom, fn ($q) => $q->whereDate('property_lease_schedules.due_date', '>=', $filters->dateFrom))
            ->when($filters->dateTo,   fn ($q) => $q->whereDate('property_lease_schedules.due_date', '<=', $filters->dateTo))
            ->when($filters->propertyId, fn ($q) => $q->whereHas('lease', fn ($q) => $q->where('property_id', $filters->propertyId)));

        $required  = (float) (clone $query)->sum('property_lease_schedules.amount');
        $paid      = (float) (clone $query)->sum('property_lease_schedules.paid_amount');
        $remaining = (float) (clone $query)->sum('property_lease_schedules.remaining_amount');
        $overdue   = (float) (clone $query)->where('property_lease_schedules.status', 'overdue')
                                           ->sum('property_lease_schedules.remaining_amount');
        $vat       = $this->vatPortion(clone $query);

        return [
            'applies'      => true,
            'required'     => round($required, 2),
            'paid'         => round($paid, 2),
            'remaining'    => round($remaining, 2),
            'overdue'      => round($overdue, 2),
            'vat'          => round($vat, 2),
            'net_of_vat'   => round($required - $vat, 2),
            'payment_rate' => $required > 0 ? round(($paid / $required) * 100, 2) : 0,
        ];
    }

    /**
     * جدول أقساط الملاك لا يحمل عمود ضريبة — المبلغ شامل لها.
     *
     * الاشتقاق آمن لأن التوليد التلقائي يضرب في (1 + rate/100)، والإدخال اليدوي
     * يرفضه النظام ما لم يساوِ مجموعُه إجماليَّ العقد شامل الضريبة. فحصة
     * الضريبة من أي قسط = amount × rate / (100 + rate).
     */
    private function vatPortion($query): float
    {
        return (float) $query
            ->join('property_leases', 'property_leases.id', '=', 'property_lease_schedules.property_lease_id')
            ->selectRaw('COALESCE(SUM(property_lease_schedules.amount * property_leases.vat_rate / (100 + property_leases.vat_rate)), 0) as vat')
            ->value('vat');
    }

    /**
     * تفصيل الصادر حسب كل عقار مستأجر
     */
    public function byProperty(ReportFilters $filters): array
    {
        return PropertyLease::query()
            ->with('property')
            ->where('status', 'active')
            ->when($filters->propertyId, fn ($q) => $q->where('property_id', $filters->propertyId))
            ->when($filters->unitId, fn ($q) => $q->whereRaw('1 = 0'))
            ->get()
            ->map(function ($lease) use ($filters) {
                $schedules = $lease->schedules()
                    ->when($filters->dateFrom, fn ($q) => $q->whereDate('due_date', '>=', $filters->dateFrom))
                    ->when($filters->dateTo,   fn ($q) => $q->whereDate('due_date', '<=', $filters->dateTo))
                    ->get();

                return [
                    'property_id'   => $lease->property_id,
                    'property_name' => $lease->property?->name ?? '—',
                    'owner_name'    => $lease->owner_name,
                    'required'      => round($schedules->sum('amount'), 2),
                    'paid'          => round($schedules->sum('paid_amount'), 2),
                    'remaining'     => round($schedules->sum('remaining_amount'), 2),
                    'end_date'      => $lease->end_date->format('Y/m/d'),
                ];
            })
            ->toArray();
    }
}
