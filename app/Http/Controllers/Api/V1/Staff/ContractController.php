<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Contract\Models\Contract;
use App\Http\Resources\Api\V1\ContractResource;
use Illuminate\Http\Request;

class ContractController extends ApiController
{
    public function index(Request $request)
    {
        $query = Contract::query()
            ->with(['tenant', 'unit.property'])
            ->when($request->filled('tenant_id'), fn ($q) => $q->where('tenant_id', $request->integer('tenant_id')))
            ->when($request->filled('unit_id'), fn ($q) => $q->where('unit_id', $request->integer('unit_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->orderByDesc('start_date');

        return $this->paginated($request, $this->applyArchiveFilter($request, $query), ContractResource::class);
    }

    public function show(Contract $contract)
    {
        return ContractResource::make($contract->load(['tenant', 'unit.property']));
    }
}
