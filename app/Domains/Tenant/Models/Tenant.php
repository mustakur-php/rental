<?php

namespace App\Domains\Tenant\Models;

use App\Support\IdentifierHash;
use App\Traits\LogsModelActivity;
use App\Domains\Attachment\Models\Attachment;
use App\Domains\Contract\Models\Contract;
use App\Domains\Payment\Models\Payment;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Tenant extends Model
{
    use HasFactory, LogsModelActivity;

    protected string $activityLogName = 'tenants';

    protected $fillable = [
        'code',
        'type',
        'name',
        'mobile',
        'email',
        'address',
        'notes',
        'status',
        'national_id',
        'nationality',
        'birth_date',
        'company_name',
        'commercial_registration',
        'contact_person_name',
        'contact_person_mobile',
        'archived_at',
        'archived_reason',
        'archived_notes',
    ];

    protected $casts = [
        'birth_date' => 'date',
        'archived_at' => 'datetime',
        'anonymized_at' => 'datetime',
        // مشفَّر في مكانه (CMP-02). ليس في fillable عمود البصمة:
        // يُحسب هنا لا من نموذج الواجهة.
        'national_id' => 'encrypted',
    ];

    /**
     * سجل الحركات يُسجّل كل حقول fillable، و Eloquent يفكّ التشفير
     * عند القراءة — فالقيمة التي يراها المسجّل هي النص الصريح.
     * بدون هذا الاستثناء يصير activity_log جدولاً غير مشفَّر يحمل كل
     * رقم هوية مرّ بالنظام، ويُعرض في شاشة سجل الحركات.
     */
    protected array $activitylogExcept = ['national_id'];

    protected static function booted(): void
    {
        static::saving(function (self $tenant): void {
            // الشرط لا زينة: لو جُلب الصف بـ select لا يشمل
            // national_id، لعاد null وكُتبت بصمةٌ فارغة فوق الصحيحة.
            if (array_key_exists('national_id', $tenant->getAttributes())) {
                $tenant->national_id_hash = IdentifierHash::of($tenant->national_id);
            }
        });
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function activeContracts(): HasMany
    {
        return $this->hasMany(Contract::class)->notArchived()->where('status', 'active');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'attachable');
    }

    public function scopeIndividuals($query)
    {
        return $query->where('type', 'individual');
    }

    public function scopeCompanies($query)
    {
        return $query->where('type', 'company');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeNotArchived($query)
    {
        return $query->whereNull('archived_at');
    }

    public function scopeArchived($query)
    {
        return $query->whereNotNull('archived_at');
    }
}
