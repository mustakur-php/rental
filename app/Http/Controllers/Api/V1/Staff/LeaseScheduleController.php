<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Domains\Property\Actions\RegisterLeasePaymentAction;
use App\Domains\Property\Models\PropertyLeaseSchedule;
use App\Enums\PaymentMethod;
use App\Http\Resources\Api\V1\LeaseScheduleResource;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * أقساط الملاك: ما يدفعه المكتب لا ما يُحصَّل منه.
 *
 * مفصولةٌ عن PaymentController لأنها ليست الكيان نفسه بصياغةٍ أخرى: لا
 * صفّ في جدول payments لها، ولا قيد معاكس، والسداد يُسجَّل بتعديل القسط.
 * وجمعُهما تحت «دفعة» واحدة كان سيُلزم كل نقطةٍ بالتمييز بينهما داخلياً،
 * وهو ما يُنسى في واحدة فيُعرض مالُ المكتب مكان مال المستأجر.
 */
class LeaseScheduleController extends ApiController
{
    public function index(Request $request)
    {
        $query = PropertyLeaseSchedule::query()
            ->with(['lease.property'])
            ->when($request->filled('property_lease_id'),
                fn ($q) => $q->where('property_lease_id', $request->integer('property_lease_id')))
            ->when($request->filled('status'),
                fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('property_id'), fn ($q) => $q->whereHas('lease',
                fn ($l) => $l->where('property_id', $request->integer('property_id'))))
            ->when($request->filled('from'),
                fn ($q) => $q->whereDate('due_date', '>=', $request->string('from')))
            ->when($request->filled('to'),
                fn ($q) => $q->whereDate('due_date', '<=', $request->string('to')))
            ->orderBy('due_date');

        // الأرشفة على عقد المالك لا على القسط، فالفلتر عبر العلاقة.
        // والمؤرشف مستثنى افتراضاً ومضمومٌ بطلبٍ صريح، كبقية النقاط:
        // الالتزام قائمٌ محاسبياً وإن أُرشف العقد (DEC-02).
        if (! $request->boolean('include_archived')) {
            $query->whereHas('lease', fn ($l) => $l->whereNull('archived_at'));
        }

        return $this->paginated($request, $query, LeaseScheduleResource::class);
    }

    public function show(PropertyLeaseSchedule $leaseSchedule)
    {
        return LeaseScheduleResource::make($leaseSchedule->load('lease.property'));
    }

    /**
     * تسجيل دفعة مالك.
     *
     * المتحكّم لا يحسب مالاً: RegisterLeasePaymentAction يملك القفل على
     * القسط وحصر مفردة طرق الدفع وحدود المبلغ. وهو الفعل الذي تُناديه
     * الشاشة نفسها، فلا يتباعد المساران كما تباعدا قبل الاستخراج.
     */
    public function store(Request $request, PropertyLeaseSchedule $leaseSchedule, RegisterLeasePaymentAction $action)
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'payment_method' => ['required', Rule::in(PaymentMethod::values())],
            'paid_at' => ['required', 'date'],
            'reference_number' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:64'],
        ], [
            'amount.required' => 'المبلغ إلزامي.',
            'amount.numeric' => 'المبلغ يجب أن يكون رقماً.',
            'amount.min' => 'المبلغ يجب أن يكون أكبر من صفر.',
            'payment_method.required' => 'طريقة الدفع إلزامية.',
            'payment_method.in' => 'طريقة الدفع غير معتمدة.',
            'paid_at.required' => 'تاريخ الدفع إلزامي.',
            'paid_at.date' => 'تاريخ الدفع غير صالح.',
            'reference_number.required' => 'رقم المرجع / الحوالة إلزامي.',
            'reference_number.max' => 'رقم المرجع يجب ألا يتجاوز 100 حرف.',
            'notes.max' => 'الملاحظة يجب ألا تتجاوز 1000 حرف.',
            'idempotency_key.required' => 'مفتاح منع التكرار إلزامي لتسجيل الدفعات.',
            'idempotency_key.min' => 'مفتاح منع التكرار قصير — 8 محارف على الأقل.',
            'idempotency_key.max' => 'مفتاح منع التكرار يجب ألا يتجاوز 64 محرفاً.',
        ]);

        return $this->idempotent($request, $data['idempotency_key'], LeaseScheduleResource::class,
            fn (string $key) => $action->execute([
                'property_lease_schedule_id' => $leaseSchedule->id,
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'paid_at' => $data['paid_at'],
                'reference_number' => $data['reference_number'],
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $key,
                'user_id' => $request->user()->id,
            ]));
    }
}
