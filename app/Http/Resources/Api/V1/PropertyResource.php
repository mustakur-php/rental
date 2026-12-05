<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PropertyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'             => $this->id,
            'code'           => $this->code,
            'name'           => $this->name,
            'type'           => $this->type,
            'ownership_type' => $this->ownership_type,
            'city'           => $this->city,
            'district'       => $this->district,
            'address'        => $this->address,
            'status'         => $this->status,
            'company_id'     => $this->company_id,
            'is_archived'    => $this->archived_at !== null,

            // تُحمَّل عند الطلب وحده: whenLoaded يمنع استعلام N+1 من
            // أن يُولد من المخرَج نفسه بلا أن يُنتبه.
            'units_count'    => $this->whenCounted('units'),
            'units'          => UnitResource::collection($this->whenLoaded('units')),
        ];
    }
}
