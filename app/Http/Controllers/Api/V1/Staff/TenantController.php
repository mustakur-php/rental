<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Tenant\Models\Tenant;
use App\Http\Resources\Api\V1\TenantResource;
use Illuminate\Http\Request;

class TenantController extends ApiController
{
    public function index(Request $request)
    {
        $query = Tenant::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('search'), fn ($q) => $q->where(
                fn ($w) => $w->where('name', 'like', '%'.$request->string('search').'%')
                    ->orWhere('code', 'like', '%'.$request->string('search').'%')
                    ->orWhere('mobile', 'like', '%'.$request->string('search').'%')
            ))
            ->orderBy('name');

        return $this->paginated($request, $this->applyArchiveFilter($request, $query), TenantResource::class);
    }

    public function show(Tenant $tenant)
    {
        return TenantResource::make($tenant);
    }
}
