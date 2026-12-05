<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ContractResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'code'        => $this->code,
            'tenant_id'   => $this->tenant_id,
            'unit_id'     => $this->unit_id,
            'start_date'  => $this->start_date?->toDateString(),
            'end_date'    => $this->end_date?->toDateString(),
            'status'      => $this->status instanceof \BackedEnum
                ? $this->status->value
                : $this->status,

            // المبالغ نصوصٌ لا أعداد عائمة: الفاصلة العائمة تفقد الهللات
            // في تجميع العميل، والمبلغ المالي لا يُقارَب.
            'amounts'     => [
                'total_contract' => (string) $this->total_contract_amount,
                'vat_rate'       => (string) $this->vat_rate,
                'vat'            => (string) $this->vat_amount,
                'total_with_vat' => (string) $this->total_with_vat,
                'deposit'        => (string) $this->deposit_amount,
                'currency'       => $this->currency ?? 'SAR',
            ],

            'payment_cycle'      => $this->payment_cycle,
            'installments_count' => $this->installments_count,
            'ejar_number'        => $this->ejar_number,
            'termination_date'   => $this->termination_date?->toDateString(),
            'is_archived'        => $this->archived_at !== null,

            'tenant' => TenantResource::make($this->whenLoaded('tenant')),
            'unit'   => UnitResource::make($this->whenLoaded('unit')),
        ];
    }
}
