<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\PaymentMethod;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * قسط مالك: ما يدفعه المكتب لمالك العقار المستأجَر.
 *
 * قائمةٌ صريحة لا $this->resource: owner_iban مشفَّر في مكانه ويفكّه
 * الـ cast عند القراءة (CMP-02 و SEC-11)، فأي مخرَجٍ يمرّ على الموديل
 * كاملاً يكشف حساباً بنكياً. واسم المالك وجوّاله مكشوفان بقصد — التطبيق
 * يحتاجهما للتواصل.
 */
class LeaseScheduleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'property_lease_id' => $this->property_lease_id,
            'installment_no' => $this->installment_no,
            'due_date' => $this->due_date?->toDateString(),

            'amounts' => [
                'total' => (string) $this->amount,
                'paid' => (string) $this->paid_amount,
                'remaining' => (string) $this->remaining_amount,
            ],

            'status' => $this->status,
            'paid_at' => $this->paid_at?->toDateString(),

            // آخر طريقةٍ ومرجعٍ لا سجلّهما: دفعة المالك تُسجَّل بتعديل هذا
            // الصفّ، فالدفعة الجزئية الثانية تستبدل مرجع الأولى ولا يبقى
            // لها أثر. نقصٌ بنيويّ قائم، يُسمّى هنا ولا يُوهم العميل بغيره.
            'last_payment_method' => $this->payment_method,
            'last_payment_method_label' => PaymentMethod::describe($this->payment_method),
            'last_reference_number' => $this->reference_number,

            'notes' => $this->notes,

            'lease' => $this->whenLoaded('lease', fn () => [
                'id' => $this->lease->id,
                'property_id' => $this->lease->property_id,
                'owner_name' => $this->lease->owner_name,
                'owner_mobile' => $this->lease->owner_mobile,
                'lease_contract_number' => $this->lease->lease_contract_number,
                'is_archived' => $this->lease->archived_at !== null,
                'property' => $this->lease->relationLoaded('property') && $this->lease->property
                    ? ['id' => $this->lease->property->id, 'name' => $this->lease->property->name]
                    : null,
            ]),
        ];
    }
}
