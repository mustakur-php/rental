{{--
    مودال ملاحظة القسط. كان هذا النصّ مكرّراً حرفياً في ثلاثة قوالب
    (جدول عقد المستأجر، دفعات المستأجرين، دفعات الملاك) ولا يختلف إلا
    في كلمة واحدة من النصّ الإرشادي، فصار تغيير أي شيء فيه ثلاث تعديلات
    يسهل أن ينساها المرء في واحد منها.

    يعمل مع App\Traits\ManagesScheduleModals.

    نطاق مكوّن Blade معزول عن الكومبوننت الأب، فحالة الظهور تُمرَّر
    صراحةً بـ :show. أمّا wire:model و wire:click فنصوص يحلّها Livewire
    في المتصفح مقابل الكومبوننت، لا Blade، فلا تحتاج تمريراً.
--}}
@props(['show', 'subject' => 'العميل'])

@if($show)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4"
         wire:click.self="$set('showNoteModal', false)">
        <div class="w-full max-w-md rounded-3xl bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <h3 class="font-bold text-slate-900">📝 ملاحظات الدفعة</h3>
                <button wire:click="$set('showNoteModal', false)" class="text-slate-400 hover:text-slate-600">✕</button>
            </div>
            <div class="px-6 py-5">
                <textarea wire:model="noteText" rows="5"
                    class="w-full rounded-2xl border border-slate-200 bg-slate-50 px-4 py-3 text-sm focus:border-amber-400 focus:outline-none focus:ring-2 focus:ring-amber-100"
                    placeholder="اكتب ملاحظاتك هنا... (متابعة {{ $subject }}، تواصل، وعود دفع، إلخ)"></textarea>
            </div>
            <div class="flex justify-end gap-3 border-t border-slate-100 px-6 py-4">
                <button wire:click="$set('showNoteModal', false)" class="erp-btn-soft">إلغاء</button>
                <button wire:click="saveNote" wire:loading.attr="disabled" wire:target="saveNote"
                        class="rounded-2xl bg-amber-500 px-5 py-2.5 text-sm font-bold text-white hover:bg-amber-600 disabled:opacity-60">
                    حفظ الملاحظة
                </button>
            </div>
        </div>
    </div>
@endif
