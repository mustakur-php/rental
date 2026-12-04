<?php

namespace App\Domains\Report\Services;

use App\Domains\Report\DTOs\ReportFilters;

class NetReportService
{
    public function __construct(
        private IncomeReportService   $income,
        private OutgoingReportService $outgoing,
    ) {}

    /**
     * الصافي = الوارد - الصادر
     */
    public function summary(ReportFilters $filters): array
    {
        $inc = $this->income->summary($filters);
        $out = $this->outgoing->summary($filters);

        // عند الفلترة بوحدة أو مستأجر لا يوجد صادر قابل للنسبة، فالفرق غير
        // معرَّف. إرجاع null أصدق من صفر يُقرأ كربح.
        $applies     = $out['applies'];
        $netRequired = $applies ? round($inc['required'] - $out['required'], 2) : null;
        // كلا الطرفين على أساس الاستحقاق (إصلاح FIN-02): جانب الملاك لا
        // يملك سجل دفعات بتواريخ فلا يُقاس نقدياً أصلاً، فطرحُ رقمٍ نقدي
        // من رقم استحقاق كان يطرح أساسَي قياس مختلفين.
        $netPaid     = $applies ? round($inc['accrual_collected'] - $out['paid'], 2) : null;
        $netOfVat    = $applies ? round($inc['net_of_vat'] - $out['net_of_vat'], 2) : null;

        return [
            'outgoing_applies'   => $applies,

            // الفرق بعد استبعاد الضريبة من الطرفين — الأقرب لهامش حقيقي
            'net_of_vat'         => $netOfVat,
            'income_vat'         => $inc['vat'],
            'outgoing_vat'       => $out['vat'],

            // الوارد
            'income_required'    => $inc['required'],
            'income_paid'        => $inc['accrual_collected'],
            'income_cash'        => $inc['cash_received'],
            'income_remaining'   => $inc['remaining'],
            'income_rate'        => $inc['collection_rate'],

            // الصادر
            'outgoing_required'  => $out['required'],
            'outgoing_paid'      => $out['paid'],
            'outgoing_remaining' => $out['remaining'],
            'outgoing_overdue'   => $out['overdue'],
            'outgoing_rate'      => $out['payment_rate'],

            // الصافي
            'net_required'       => $netRequired,
            'net_paid'           => $netPaid,
            // الهامش يُقاس على أساس صافي الضريبة من الطرفين
            'net_margin'         => ($applies && $inc['net_of_vat'] > 0)
                                    ? round(($netOfVat / $inc['net_of_vat']) * 100, 2)
                                    : null,
        ];
    }

    /**
     * الصافي حسب كل عقار
     */
    public function byProperty(ReportFilters $filters): array
    {
        $incomeByProp   = collect($this->income->byProperty($filters))->keyBy('property_id');
        $outgoingByProp = collect($this->outgoing->byProperty($filters))->keyBy('property_id');

        $allIds = $incomeByProp->keys()->merge($outgoingByProp->keys())->unique();

        return $allIds->map(function ($id) use ($incomeByProp, $outgoingByProp) {
            $inc = $incomeByProp->get($id,  ['property_name' => '—', 'paid_total' => 0, 'required' => 0, 'collected' => 0]);
            $out = $outgoingByProp->get($id, ['property_name' => '—', 'owner_name' => '—', 'paid' => 0, 'required' => 0, 'remaining' => 0]);

            // الطرح على أساس الاستحقاق من الطرفين.
            //
            // كان الصافي يطرح نقداً وارداً (payments.payment_date) من مستحقات
            // ملاك (due_date) — كميتان بمقياسين مختلفين، فالناتج بلا معنى.
            // ولا يمكن توحيدهما نقدياً: دفعات الملاك بلا سجل بتواريخ.
            $incomeCollected  = (float) ($inc['collected'] ?? 0);
            $incomeRequired   = (float) ($inc['required'] ?? 0);
            $incomeCash       = (float) ($inc['paid_total'] ?? 0);
            $outgoingPaid     = (float) ($out['paid'] ?? 0);
            $outgoingRequired = (float) ($out['required'] ?? 0);
            $outgoingRemaining= (float) ($out['remaining'] ?? 0);
            $net              = round($incomeCollected - $outgoingPaid, 2);

            return [
                'property_id'        => $id,
                'property_name'      => $inc['property_name'] !== '—' ? $inc['property_name'] : ($out['property_name'] ?? '—'),
                'income_required'    => $incomeRequired,
                'income_paid'        => $incomeCollected,
                'income_cash'        => $incomeCash,
                'outgoing_paid'      => $outgoingPaid,
                'outgoing_required'  => $outgoingRequired,
                'outgoing_remaining' => $outgoingRemaining,
                'net'                => $net,
                'is_leased'          => isset($out['owner_name']) && $out['owner_name'] !== '—',
                'owner_name'         => $out['owner_name'] ?? '—',
            ];
        })->values()->toArray();
    }
}
