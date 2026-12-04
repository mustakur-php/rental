<?php

namespace App\Livewire\Tenants;

use App\Domains\Tenant\Models\Tenant;
use App\Domains\Tenant\Services\DataRetentionService;
use App\Domains\Tenant\Services\DataSubjectService;
use App\Support\ArabicPdf;
use App\Traits\HasPermissionGuard;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * نسخة بيانات صاحب البيانات وحقوقه (CMP-03).
 *
 * شاشة واحدة تُجيب ثلاثة أسئلة يحقّ لصاحب البيانات أن يسألها: ما
 * المحفوظ عنّي؟ ومتى عُدِّل؟ وماذا جرى على طلب محوي؟ والجمع في
 * DataSubjectService لا هنا — الكومبوننت يعرض ويحرس فقط.
 */
class TenantDataSubject extends Component
{
    use HasPermissionGuard;

    public Tenant $tenant;

    public bool $confirmingErasure = false;

    public string $erasureNote = '';

    public function mount(Tenant $tenant): void
    {
        $this->tenant = $tenant;
    }

    public function confirmErasure(): void
    {
        $this->confirmingErasure = true;
    }

    public function cancelErasure(): void
    {
        $this->confirmingErasure = false;
        $this->erasureNote = '';
    }

    /**
     * طلب محو من صاحب البيانات.
     *
     * الفعل واحد لنتيجتين: يُنفَّذ إن كان مستحقّاً، ويُرفض بسبب مسجَّل
     * إن لم يكن — والقرار في الخدمة لا هنا، كي يكون الحكم في موضع واحد
     * ويُختبر بلا واجهة.
     */
    public function requestErasure(DataRetentionService $retention): void
    {
        if (! $this->requirePermission('tenants.anonymize')) {
            return;
        }

        $this->confirmingErasure = false;

        try {
            $retention->requestErasure($this->tenant, trim($this->erasureNote) ?: null);
        } catch (ValidationException $e) {
            $this->erasureNote = '';
            $this->tenant->refresh();
            $this->dispatch('notify', message: $e->errors()['tenant'][0] ?? 'تعذّر المحو');

            return;
        }

        $this->erasureNote = '';
        $this->tenant->refresh();
        $this->dispatch('notify', message: 'نُفِّذ المحو. السجل المالي والعقود كما هي.');
    }

    public function exportPdf(DataSubjectService $subject)
    {
        if (! $this->requirePermission('tenants.data_subject')) {
            return null;
        }

        $report = $subject->report($this->tenant);

        return ArabicPdf::download(
            view('tenants.pdf.data-subject', $report)->render(),
            'بيانات-'.$this->tenant->code.'-'.now()->format('Ymd')
        );
    }

    public function render(DataSubjectService $subject)
    {
        return view('livewire.tenants.tenant-data-subject', $subject->report($this->tenant))
            ->layout('layouts.app', ['title' => 'نسخة بيانات صاحب البيانات']);
    }
}
