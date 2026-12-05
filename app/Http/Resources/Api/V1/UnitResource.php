<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UnitResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'code'            => $this->code,
            'name'            => $this->name,
            'type'            => $this->type,
            'internal_number' => $this->internal_number,
            'area'            => $this->area,
            'floor'           => $this->floor,
            'status'          => $this->status instanceof \BackedEnum
                ? $this->status->value
                : $this->status,
            'property_id'     => $this->property_id,
            'is_archived'     => $this->archived_at !== null,

            'property'        => PropertyResource::make($this->whenLoaded('property')),
        ];
    }
}
