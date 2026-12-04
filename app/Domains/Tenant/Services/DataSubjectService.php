<?php

namespace App\Domains\Tenant\Services;

use App\Domains\Tenant\Models\Tenant;
use Illuminate\Support\Collection;

/**
 * حقوق صاحب البيانات: الوصول (CMP-03).
 *
 * لم يكن في النظام موضعٌ واحد يُجيب «ما الذي تحفظونه عنّي؟». البيانات
 * موزّعة على صف المستأجر وعقوده وأقساطه ودفعاته وسجل الحركات، فكان
 * الردّ على طلبٍ كهذا نسخاً يدوياً من أربع شاشات — ولا ضمان أن الناسخ
 * لم يُغفل موضعاً. هذه الخدمة تجمعها من مصدرها.
 *
 * والتصحيح لا يحتاج آليةً جديدة: شاشة المستأجرين تُعدّل، وسجل الحركات
 * يُثبت مَن عدّل وأيّ حقل ومتى — وذلك ما تطلبه PDPL من المسؤول: أن
 * يُصحّح وأن يستطيع إثبات أنه صحّح. فقسم «تاريخ التعديلات» أدناه هو
 * إثبات التصحيح، لا شاشة أخرى.
 */
class DataSubjectService
{
    /**
     * الحقول الشخصية التي يحفظها النظام، بمسمّياتها كما تُعرض.
     *
     * تشمل ما هو خارج نطاق المحو (الاسم والجنسية والسجل التجاري وبيانات
     * شخص الاتصال) — لأن حق الوصول أوسع من حق المحو: صاحب البيانات
     * يستحقّ أن يعرف كل ما يُحفظ عنه، لا ما يُمحى فقط.
     *
     * @var array<string, string>
     */
    public const PERSONAL_FIELDS = [
        'name'                    => 'الاسم',
        'type'                    => 'النوع',
        'national_id'             => 'رقم الهوية',
        'nationality'             => 'الجنسية',
        'birth_date'              => 'تاريخ الميلاد',
        'mobile'                  => 'الجوال',
        'email'                   => 'البريد الإلكتروني',
        'address'                 => 'العنوان',
        'company_name'            => 'اسم الشركة',
        'commercial_registration' => 'السجل التجاري',
        'contact_person_name'     => 'شخص الاتصال',
        'contact_person_mobile'   => 'جوال شخص الاتصال',
        'notes'                   => 'ملاحظات',
    ];

    public function __construct(private DataRetentionService $retention) {}

    /**
     * @return array<string, mixed>
     */
    public function report(Tenant $tenant): array
    {
        return [
            'tenant'     => $tenant,
            'issued_at'  => now(),
            'personal'   => $this->personalData($tenant),
            'contracts'  => $this->contracts($tenant),
            'payments'   => $this->payments($tenant),
            'changes'    => $this->changeHistory($tenant),
            'requests'   => $this->requestHistory($tenant),
            'retention'  => [
                'years'         => $this->retention->retentionYears(),
                'eligible_from' => $this->retention->eligibleFrom($tenant)?->toDateString(),
                'anonymized_at' => $tenant->anonymized_at?->toDateString(),
                'basis'         => $this->retention->refusalReason($tenant),
            ],
        ];
    }

    /**
     * ما هو محفوظ فعلاً: الحقول الفارغة تُستبعد كي لا تُقرأ النسخة
     * كأنها إقرار بأن النظام يطلب بياناتٍ لا يحفظها.
     *
     * @return array<string, string>
     */
    public function personalData(Tenant $tenant): array
    {
        $held = [];

        foreach (self::PERSONAL_FIELDS as $field => $label) {
            $value = $tenant->getAttribute($field);

            if (blank($value)) {
                continue;
            }

            $held[$label] = $value instanceof \DateTimeInterface
                ? $value->format('Y-m-d')
                : (string) $value;
        }

        return $held;
    }

    public function contracts(Tenant $tenant): Collection
    {
        return $tenant->contracts()
            ->with('unit.property')
            ->orderBy('start_date')
            ->get();
    }

    public function payments(Tenant $tenant): Collection
    {
        return $tenant->payments()
            ->orderBy('payment_date')
            ->get();
    }

    /**
     * تعديلات بيانات المستأجر من سجل الحركات.
     *
     * تُقرأ عبر النموذج لا بـ DB::table كي تظهر القيم المنقّاة كما
     * نُقّيت: من مُحيت بياناته يرى علامة التنقية، لا قيمةً عادت من
     * جدول التدقيق بعد أن مُحيت من جدوله.
     */
    public function changeHistory(Tenant $tenant): Collection
    {
        return $this->activity($tenant)
            ->whereIn('event', ['created', 'updated'])
            ->get()
            ->map(fn ($entry) => [
                'at'      => $entry->created_at,
                'event'   => $entry->event,
                'by'      => $entry->causer?->name ?? 'النظام',
                'changed' => $this->changedFields($entry->properties['attributes'] ?? []),
            ])
            ->filter(fn ($row) => $row['changed'] !== [])
            ->values();
    }

    /**
     * طلبات صاحب البيانات وما جرى عليها: المحو ورفضه.
     *
     * هذا هو سجل الامتثال — PDPL تُجيز رفض المحو حيث يلزم الحفظ، لكنها
     * تُلزم بالرد. فيبقى الردّ مكتوباً بتاريخه وسببه.
     */
    public function requestHistory(Tenant $tenant): Collection
    {
        return $this->activity($tenant)
            ->whereIn('event', ['anonymized', 'erasure_refused'])
            ->get()
            ->map(fn ($entry) => [
                'at'      => $entry->created_at,
                'event'   => $entry->event,
                'by'      => $entry->causer?->name ?? 'النظام',
                'outcome' => $entry->event === 'anonymized' ? 'نُفِّذ المحو' : 'رُفض',
                'reason'  => $entry->properties['reason'] ?? null,
                'note'    => $entry->properties['note'] ?? null,
            ])
            ->values();
    }

    private function activity(Tenant $tenant)
    {
        return \Spatie\Activitylog\Models\Activity::query()
            ->where('subject_type', Tenant::class)
            ->where('subject_id', $tenant->getKey())
            ->with('causer')
            ->latest('id');
    }

    /**
     * أسماء الحقول المعروضة لما تغيّر، بلا قيمه.
     *
     * القيم لا تُعرض في قسم التاريخ لأنها قد تكون قيماً قديمة لحقلٍ
     * مُحي بعد ذلك — وإظهارها يُعيد من جدول التدقيق ما مُحي من جدوله.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    private function changedFields(array $attributes): array
    {
        return collect(array_keys($attributes))
            ->filter(fn (string $field) => isset(self::PERSONAL_FIELDS[$field]))
            ->map(fn (string $field) => self::PERSONAL_FIELDS[$field])
            ->values()
            ->all();
    }
}
