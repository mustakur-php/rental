<?php

namespace App\Domains\Tenant\Services;

use App\Domains\Tenant\Models\Tenant;
use App\Enums\ContractStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * سياسة الاحتفاظ بالبيانات الشخصية ومحوها (CMP-01).
 *
 * كان النظام يحفظ national_id و birth_date والجوال والبريد والعنوان
 * بلا أي سقف زمني، والأرشفة فيه إخفاءٌ لا حذف — فبيانات مستأجر غادر
 * قبل عشر سنوات تبقى كاملة إلى الأبد.
 *
 * وحذف المستأجر نفسه مستحيل في هذا المخطّط: payments.tenant_id و
 * contracts.tenant_id بـ restrictOnDelete، فالقاعدة ترفض حذف من له
 * سجل مالي. وهذا صحيح لا عيب — حذفه كان سيُفقد سجلاً مالياً واجب
 * الحفظ. فالمحو هنا محوُ المعرِّفات مع إبقاء الصف وسجله المالي:
 * البيانات الشخصية تُمحى بعد مدتها، والسجل المالي يبقى لمدته هو.
 *
 * ولا يقع المحو تلقائياً (قرار المستخدم): الشاشة تسرد المستحقّين
 * ويُقرّ المستخدم كل حالة، لأنه غير قابل للاسترجاع.
 */
class DataRetentionService
{
    /**
     * الحقول التي تُمحى.
     *
     * الاسم ليس فيها: المتفق عليه خمسة حقول، والاسم ليس أحدها. وهو
     * قرارٌ له وجه — تقارير السجل المالي الباقية تبقى مقروءة — لكنه
     * يعني أن المحو ليس إخفاءً كاملاً للهوية.
     *
     * و national_id_hash يجب أن يُمحى مع الهوية: من يملك القاعدة
     * ويُخمّن رقم هوية يستطيع تأكيد المطابقة ببصمتها، فإبقاؤها يُبقي
     * أداةَ تأكيدٍ تُبطل المحو. وذكرُه هنا تحصينٌ لا ضرورة — خطّاف
     * saving في Tenant يعيد حسابه من هوية صارت null فيخرج null على
     * كل حال. تُرك مذكوراً كي لا يعتمد المحو على خطّافٍ في موضع آخر،
     * وقد تحقّقنا بالتجربة أن إسقاطه لا يُسقط اختباراً.
     */
    private const CLEARED = [
        'national_id'      => null,
        'national_id_hash' => null,
        'birth_date'       => null,
        'mobile'           => null,
        'email'            => null,
        'address'          => null,
    ];

    /** تحلّ مكان القيمة في قيود السجل المنقّاة */
    public const REDACTION_MARK = '[مُنقّى]';

    public function retentionYears(): int
    {
        return max(1, (int) config('retention.personal_data_years', 5));
    }

    public function cutoffDate(): Carbon
    {
        return now()->subYears($this->retentionYears())->startOfDay();
    }

    /**
     * المستأجرون المستحقّون للمحو.
     *
     * الشروط: لا عقد نشط، وانقضت المدة على آخر عقدٍ انتهى، ولم
     * يُمحَ سلفاً. ومن لا عقد له إطلاقاً يُقاس من تاريخ إنشائه —
     * فبياناته أيضاً بلا غرض بعد المدة، ولو لم يُبرم شيئاً.
     *
     * @return Builder<Tenant>
     */
    public function eligible(): Builder
    {
        $cutoff = $this->cutoffDate()->toDateString();

        return Tenant::query()
            ->whereNull('anonymized_at')
            ->whereDoesntHave('contracts', fn ($q) => $q->where('status', ContractStatus::Active->value))
            ->where(function ($outer) use ($cutoff) {
                // ① له عقود، ولا واحد منها انتهى بعد الحدّ
                $outer->where(function ($q) use ($cutoff) {
                    $q->whereHas('contracts')
                        ->whereDoesntHave('contracts', fn ($c) => $c->whereRaw(
                            'COALESCE(termination_date, end_date) >= ?',
                            [$cutoff]
                        ));
                })
                    // ② أو لا عقد له إطلاقاً، وأُنشئ قبل الحدّ
                    ->orWhere(function ($q) use ($cutoff) {
                        $q->whereDoesntHave('contracts')
                            ->whereDate('created_at', '<', $cutoff);
                    });
            });
    }

    /**
     * يمحو معرّفات مستأجر واحد.
     *
     * @throws ValidationException إن لم يكن مستحقّاً
     */
    public function anonymize(Tenant $tenant): Tenant
    {
        if (! $this->isEligible($tenant)) {
            throw ValidationException::withMessages([
                'tenant' => 'هذا المستأجر غير مستحقّ للمحو: إمّا له عقد نشط، أو لم تنقضِ المدة، أو مُحي سلفاً.',
            ]);
        }

        // ما كان يحمل قيمةً فعلاً — يُسجَّل بأسماء الحقول لا بقيمها.
        $cleared = array_keys(array_filter(
            self::CLEARED,
            fn ($_, string $field) => filled($tenant->getAttribute($field)),
            ARRAY_FILTER_USE_BOTH
        ));

        // الكتابة على الموديل لا بـ DB::table: البصمة تُحسب في saving.
        //
        // والسجل التلقائي يُعطَّل لهذه الكتابة وحدها: logOnlyDirty يكتب
        // قيد "updated" يحمل old.mobile و old.email و old.address —
        // أي أن المحو كان يُثبّت ما محاه في جدولٍ يُعرض في شاشة سجل
        // الحركات. القيد الصريح أدناه يُغني عنه: يُسمّي الحقول بلا قيمها.
        $tenant->disableLogging();
        $tenant->forceFill(self::CLEARED + ['anonymized_at' => now()])->save();
        $tenant->enableLogging();

        // قبل القيد الصريح: التنقية تمرّ على القيود القائمة، والقيد
        // الصريح لا يحمل قيماً فلا يضرّه أن يأتي بعدها.
        $redactedEntries = $this->redactActivityLog($tenant);

        // قيدٌ صريح لا اتّكالاً على سجل الحقول التلقائي: anonymized_at
        // ليس في fillable فلا يُسجَّل، ومن لم يكن يحمل معرّفات أصلاً
        // لا يتغيّر فيه حقلٌ مسجَّل — فكان فعلٌ لا يُسترجع يمرّ بلا
        // أثر. وحتى حين تتغيّر حقول، لا يُميّز سجلُها محواً نظامياً
        // من تعديلٍ عادي في شاشة المستأجر. والقيد يحمل أسماء الحقول
        // لا قيمها: كتابة الهوية في خاصيّات السجل تُعيد التسريب الذي
        // أُغلق في CMP-02.
        activity('tenants')
            ->performedOn($tenant)
            ->event('anonymized')
            ->withProperties([
                'cleared_fields'   => $cleared,
                'retention_years'  => $this->retentionYears(),
                'redacted_entries' => $redactedEntries,
            ])
            ->log('محو المعرّفات الشخصية بعد انقضاء مدة الاحتفاظ');

        return $tenant->refresh();
    }

    public function isEligible(Tenant $tenant): bool
    {
        return $this->eligible()->whereKey($tenant->getKey())->exists();
    }

    /**
     * التاريخ الذي يصير فيه المحو مستحقّاً، أو null إن كانت العلاقة
     * قائمة بعقد نشط فلا تاريخ له أصلاً.
     *
     * يُستعمل في رد طلب المحو (CMP-03) ليكون الرفض مُعلَّلاً بتاريخ لا
     * بعبارة عامة.
     */
    public function eligibleFrom(Tenant $tenant): ?Carbon
    {
        if ($this->hasActiveContract($tenant)) {
            return null;
        }

        $lastEnd = $tenant->contracts()
            ->selectRaw('MAX(COALESCE(termination_date, end_date)) as last_end')
            ->value('last_end');

        $basis = $lastEnd ? Carbon::parse($lastEnd) : $tenant->created_at;

        return $basis?->copy()->addYears($this->retentionYears())->startOfDay();
    }

    /**
     * طلب محو من صاحب البيانات (CMP-03).
     *
     * قرار المستخدم: يُرفض بسبب مسجَّل حتى تنقضي المدة. والرفض نفسه
     * وثيقة امتثال — PDPL تُجيز الرفض حيث يلزم الحفظ لالتزام نظامي أو
     * لتنفيذ عقد، لكنها تُلزم بالرد. فيُسجَّل الطلب ورده وسببه وتاريخ
     * الاستحقاق، ويبقى القيد ولو مُحي المستأجر بعد ذلك.
     *
     * @throws ValidationException إن كان الطلب مرفوضاً
     */
    public function requestErasure(Tenant $tenant, ?string $note = null): Tenant
    {
        if ($this->isEligible($tenant)) {
            return $this->anonymize($tenant);
        }

        $reason = $this->refusalReason($tenant);

        activity('tenants')
            ->performedOn($tenant)
            ->event('erasure_refused')
            ->withProperties([
                'reason'        => $reason,
                'eligible_from' => $this->eligibleFrom($tenant)?->toDateString(),
                'note'          => $note ?: null,
            ])
            ->log('رُفض طلب محو من صاحب البيانات');

        throw ValidationException::withMessages(['tenant' => $reason]);
    }

    public function refusalReason(Tenant $tenant): string
    {
        if ($tenant->anonymized_at !== null) {
            return 'مُحيت معرّفات هذا المستأجر سلفاً، فلا شيء يُمحى.';
        }

        if ($this->hasActiveContract($tenant)) {
            return 'له عقد نشط: بياناته لازمة لتنفيذ العقد، فلا يسقط حفظها بالطلب.';
        }

        $from = $this->eligibleFrom($tenant)?->toDateString() ?? '—';

        return 'السجل المالي واجب الحفظ '.$this->retentionYears()
            .' سنوات من انتهاء آخر عقد؛ يصير المحو مستحقّاً في '.$from.'.';
    }

    private function hasActiveContract(Tenant $tenant): bool
    {
        return $tenant->contracts()
            ->where('status', ContractStatus::Active->value)
            ->exists();
    }

    /**
     * ينقّي قيم المعرّفات من قيود سجل الحركات التاريخية.
     *
     * محوُ صف المستأجر وحده كان يترك الثغرة مفتوحة: logOnlyDirty يحفظ
     * القيمة القديمة والجديدة لكل تعديل، فجوالٌ عُدِّل مرّة يبقى في
     * activity_log وتعرضه شاشة سجل الحركات. فالمحو الذي لا يمسّ السجل
     * محوٌ في الواجهة لا في البيانات.
     *
     * قرار المستخدم: تنقية القيم مع إبقاء هيكل التدقيق. فيبقى القيد
     * ومن عدّل ومتى وأيّ حقل — وتُستبدل القيمة بعلامة. وبذلك يُستوفى
     * حق المحو بلا أن يُفقد تاريخ التدقيق، وله هو مدة حفظٍ أخرى.
     *
     * بـ PHP لا بدوال JSON في SQL: الأولى تعمل على المحرّكَين، والثانية
     * تختلف صياغتها بين MySQL و SQLite.
     *
     * @return int عدد القيود التي نُقّيت
     */
    public function redactActivityLog(Tenant $tenant): int
    {
        $fields = array_keys(self::CLEARED);
        $redacted = 0;

        DB::table('activity_log')
            ->where('subject_type', Tenant::class)
            ->where('subject_id', $tenant->getKey())
            ->orderBy('id')
            ->each(function (object $row) use ($fields, &$redacted) {
                $properties = json_decode((string) $row->properties, true);

                if (! is_array($properties)) {
                    return;
                }

                $changed = false;

                foreach (['attributes', 'old'] as $bag) {
                    if (! isset($properties[$bag]) || ! is_array($properties[$bag])) {
                        continue;
                    }

                    foreach ($fields as $field) {
                        // المفتاح موجود وقيمته ليست null ولا منقّاة سلفاً
                        if (array_key_exists($field, $properties[$bag])
                            && $properties[$bag][$field] !== null
                            && $properties[$bag][$field] !== self::REDACTION_MARK) {
                            $properties[$bag][$field] = self::REDACTION_MARK;
                            $changed = true;
                        }
                    }
                }

                if (! $changed) {
                    return;
                }

                DB::table('activity_log')
                    ->where('id', $row->id)
                    ->update(['properties' => json_encode($properties, JSON_UNESCAPED_UNICODE)]);

                $redacted++;
            });

        return $redacted;
    }
}
