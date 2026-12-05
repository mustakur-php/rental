<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Payment\Models\Payment;
use App\Http\Resources\Api\V1\PaymentResource;
use Illuminate\Http\Request;

class PaymentController extends ApiController
{
    public function index(Request $request)
    {
        $query = Payment::query()
            ->when($request->filled('contract_id'), fn ($q) => $q->where('contract_id', $request->integer('contract_id')))
            ->when($request->filled('tenant_id'), fn ($q) => $q->where('tenant_id', $request->integer('tenant_id')))
            ->when($request->filled('property_id'), fn ($q) => $q->where('property_id', $request->integer('property_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('payment_date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('payment_date', '<=', $request->string('to')))
            ->orderByDesc('payment_date');

        // الدفعات لا تُؤرشف: لا عمود archived_at فيها، فلا فلتر أرشفة
        return $this->paginated($request, $query, PaymentResource::class);
    }

    public function show(Payment $payment)
    {
        return PaymentResource::make($payment);
    }
}
