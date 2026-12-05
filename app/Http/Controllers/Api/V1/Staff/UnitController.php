<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Unit\Models\Unit;
use App\Http\Resources\Api\V1\UnitResource;
use Illuminate\Http\Request;

class UnitController extends ApiController
{
    public function index(Request $request)
    {
        $query = Unit::query()
            ->with('property')
            ->when($request->filled('property_id'), fn ($q) => $q->where('property_id', $request->integer('property_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('search'), fn ($q) => $q->where(
                fn ($w) => $w->where('name', 'like', '%'.$request->string('search').'%')
                    ->orWhere('code', 'like', '%'.$request->string('search').'%')
            ))
            ->orderBy('code');

        return $this->paginated($request, $this->applyArchiveFilter($request, $query), UnitResource::class);
    }

    public function show(Unit $unit)
    {
        return UnitResource::make($unit->load('property'));
    }
}
