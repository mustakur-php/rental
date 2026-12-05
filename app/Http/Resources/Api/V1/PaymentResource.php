<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'code'        => $this->code,
            'contract_id' => $this->contract_id,
            'tenant_id'   => $this->tenant_id,
            'unit_id'     => $this->unit_id,
            'property_id' => $this->property_id,

            'amount'       => (string) $this->amount,
            'payment_date' => $this->payment_date?->toDateString(),

            // القيمة الخام والتسمية معاً: الخام لتفريع العميل، والتسمية
            // لعرضه. و describe تتسامح مع الطرق غير المعتمدة القديمة
            // (FIN-09) فلا يسقط صفٌّ قديم من المخرَج.
            'method'       => $this->method,
            'method_label' => PaymentMethod::describe($this->method),

            'reference_number' => $this->reference_number,
            'status'           => $this->status instanceof \BackedEnum
                ? $this->status->value
                : $this->status,

            // قيد التصحيح مبلغٌ سالب يشير إلى أصله (FIN-08): بلا هذا
            // الحقل يقرأ العميل دفعتين حيث واحدةٌ صُحّحت.
            'reverses_payment_id' => $this->reverses_payment_id,

            'contract' => ContractResource::make($this->whenLoaded('contract')),
        ];
    }
}
