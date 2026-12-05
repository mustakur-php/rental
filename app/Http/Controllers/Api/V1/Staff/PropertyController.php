<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Property\Models\Property;
use App\Http\Resources\Api\V1\PropertyResource;
use Illuminate\Http\Request;

class PropertyController extends ApiController
{
    public function index(Request $request)
    {
        $query = Property::query()
            ->withCount('units')
            ->when($request->filled('search'), fn ($q) => $q->where(
                fn ($w) => $w->where('name', 'like', '%'.$request->string('search').'%')
                    ->orWhere('code', 'like', '%'.$request->string('search').'%')
            ))
            ->when($request->filled('company_id'), fn ($q) => $q->where('company_id', $request->integer('company_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderBy('code');

        return $this->paginated($request, $this->applyArchiveFilter($request, $query), PropertyResource::class);
    }

    public function show(Property $property)
    {
        return PropertyResource::make($property->loadCount('units'));
    }
}
