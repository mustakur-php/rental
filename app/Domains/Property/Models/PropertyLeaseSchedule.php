<?php

namespace App\Domains\Property\Models;

use App\Traits\LogsModelActivity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyLeaseSchedule extends Model
{
    /**
     * دفعة المالك تُسجَّل بتعديل هذا الصف مباشرةً — لا صف في جدول payments،
     * و paid_at لا يُضبط إلا عند السداد الكامل، و reference_number يُستبدل مع
     * كل دفعة جزئية. فبدون سجل النشاط لا يبقى أثر لمن سجّل الدفعة ولا متى.
     */
    use LogsModelActivity;

    /**
     * التحديثات وحدها. توليد الجدولة ينشئ عشرات الصفوف دفعةً وإعادة التوليد
     * تحذفها، وتسجيل ذلك يُغرق السجل بضجيج يخفي الإشارة المطلوبة: تسجيل الدفع.
     */
    protected static $recordEvents = ['updated'];

    protected $fillable = [
        'property_lease_id', 'installment_no', 'due_date',
        'amount', 'paid_amount', 'remaining_amount',
        'status', 'paid_at', 'payment_method', 'reference_number', 'notes',
    ];

    protected $casts = [
        'due_date' => 'date',
        'paid_at'  => 'date',
        'amount'          => 'decimal:2',
        'paid_amount'     => 'decimal:2',
        'remaining_amount'=> 'decimal:2',
    ];

    public function lease(): BelongsTo
    {
        return $this->belongsTo(PropertyLease::class, 'property_lease_id');
    }

    /** حقول المال والسداد فقط — لا الملاحظات ولا أرقام الأقساط */
    public function getActivitylogOptions(): \Spatie\Activitylog\LogOptions
    {
        return \Spatie\Activitylog\LogOptions::defaults()
            ->logOnly(['paid_amount', 'remaining_amount', 'status', 'paid_at', 'payment_method', 'reference_number'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('دفعات الملاك')
            ->setDescriptionForEvent(fn (string $event) => 'تم تعديل دفعة مالك');
    }
}
