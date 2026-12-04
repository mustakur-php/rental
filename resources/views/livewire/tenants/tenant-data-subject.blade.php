<div class="erp-container">
    @php
        $contractLabels = ['active' => 'نشط', 'ended' => 'منتهي', 'early_ended' => 'منتهي مبكراً', 'cancelled' => 'ملغي', 'renewed' => 'مجدد', 'draft' => 'مسودة'];
        $paymentLabels  = ['registered' => 'مسجَّلة', 'reversed' => 'مُصحَّحة', 'reversal' => 'قيد تصحيح'];
        $methodLabels   = ['bank_transfer' => 'حوالة بنكية', 'cash' => 'نقداً', 'cheque' => 'شيك', 'other' => 'أخرى'];
    @endphp

    <div class="mb-6 flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-slate-900">نسخة بيانات صاحب البيانات</h1>
            <p class="mt-1 text-sm text-slate-500">
                {{ $tenant->name }} · <span class="font-mono text-xs">{{ $tenant->code }}</span>
                · أُصدرت {{ $issued_at->format('Y/m/d H:i') }}
            </p>
        </div>

        <div class="flex gap-2">
            <button wire:click="exportPdf" wire:loading.attr="disabled" class="erp-btn-primary text-xs">
                <span wire:loading.remove wire:target="exportPdf">تصدير PDF</span>
                <span wire:loading wire:target="exportPdf">جارٍ التصدير…</span>
            </button>
            <a href="{{ route('tenants.index') }}" class="erp-btn-soft text-xs">عودة للمستأجرين</a>
        </div>
    </div>

    {{-- ── حالة الاحتفاظ ──────────────────────────────── --}}
    <div class="erp-card mb-4 p-5">
        <h2 class="mb-3 text-sm font-bold text-slate-900">أساس الحفظ ومدته</h2>

        @if($retention['anonymized_at'])
            <p class="rounded-xl bg-emerald-50 p-3 text-xs leading-relaxed text-emerald-900">
                مُحيت المعرّفات الشخصية في <b>{{ $retention['anonymized_at'] }}</b>.
                ما تبقّى معروضاً أدناه هو السجل المالي والعقود، ومدة حفظها نظامية وأطول.
            </p>
        @else
            <p class="text-xs leading-relaxed text-slate-600">
                {{ $retention['basis'] }}
            </p>
            @if($retention['eligible_from'])
                <p class="mt-2 font-mono text-xs text-slate-500">
                    تاريخ استحقاق المحو: {{ $retention['eligible_from'] }}
                </p>
            @endif
        @endif
    </div>

    {{-- ── البيانات الشخصية ───────────────────────────── --}}
    <div class="erp-card mb-4 overflow-hidden">
        <div class="border-b border-slate-100 bg-slate-50 px-5 py-3">
            <h2 class="text-sm font-bold text-slate-900">البيانات الشخصية المحفوظة</h2>
        </div>

        @if(empty($personal))
            <p class="px-5 py-8 text-center text-sm text-slate-400">لا بيانات شخصية محفوظة</p>
        @else
            <table class="w-full text-sm">
                <tbody class="divide-y divide-slate-50">
                    @foreach($personal as $label => $value)
                        <tr>
                            <td class="w-56 bg-slate-50/50 px-5 py-3 text-xs font-bold text-slate-500">{{ $label }}</td>
                            <td class="px-5 py-3 text-slate-800">{{ $value }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- ── العقود ─────────────────────────────────────── --}}
    <div class="erp-card mb-4 overflow-hidden">
        <div class="border-b border-slate-100 bg-slate-50 px-5 py-3">
            <h2 class="text-sm font-bold text-slate-900">العقود ({{ $contracts->count() }})</h2>
        </div>

        <table class="w-full text-sm">
            <thead class="border-b border-slate-100 text-right text-xs font-bold text-slate-500">
                <tr>
                    <th class="px-5 py-2">الكود</th>
                    <th class="px-5 py-2">الوحدة</th>
                    <th class="px-5 py-2">من</th>
                    <th class="px-5 py-2">إلى</th>
                    <th class="px-5 py-2">الإجمالي</th>
                    <th class="px-5 py-2">الحالة</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse($contracts as $contract)
                    <tr>
                        <td class="px-5 py-3 font-mono text-xs text-slate-600">{{ $contract->code }}</td>
                        <td class="px-5 py-3 text-slate-700">
                            {{ $contract->unit?->property?->name ?? '—' }} / {{ $contract->unit?->name ?? '—' }}
                        </td>
                        <td class="px-5 py-3 text-slate-600">{{ $contract->start_date?->format('Y/m/d') }}</td>
                        <td class="px-5 py-3 text-slate-600">
                            {{ ($contract->termination_date ?? $contract->end_date)?->format('Y/m/d') }}
                        </td>
                        <td class="px-5 py-3 font-mono text-slate-800">{{ number_format((float) $contract->total_with_vat, 2) }}</td>
                        {{-- ->value لا الحالة نفسها: status مُسنَد إلى enum، واستعماله
                             مفتاحاً للمصفوفة يرمي Illegal offset type --}}
                        <td class="px-5 py-3 text-slate-600">{{ $contractLabels[$contract->status->value] ?? $contract->status->value }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-5 py-8 text-center text-slate-400">لا عقود</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ── الدفعات ────────────────────────────────────── --}}
    <div class="erp-card mb-4 overflow-hidden">
        <div class="border-b border-slate-100 bg-slate-50 px-5 py-3">
            <h2 class="text-sm font-bold text-slate-900">الدفعات ({{ $payments->count() }})</h2>
        </div>

        <table class="w-full text-sm">
            <thead class="border-b border-slate-100 text-right text-xs font-bold text-slate-500">
                <tr>
                    <th class="px-5 py-2">الكود</th>
                    <th class="px-5 py-2">التاريخ</th>
                    <th class="px-5 py-2">المبلغ</th>
                    <th class="px-5 py-2">الطريقة</th>
                    <th class="px-5 py-2">الحالة</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse($payments as $payment)
                    <tr>
                        <td class="px-5 py-3 font-mono text-xs text-slate-600">{{ $payment->code }}</td>
                        <td class="px-5 py-3 text-slate-600">{{ $payment->payment_date?->format('Y/m/d') }}</td>
                        <td class="px-5 py-3 font-mono text-slate-800">{{ number_format((float) $payment->amount, 2) }}</td>
                        <td class="px-5 py-3 text-slate-600">{{ $methodLabels[$payment->method] ?? $payment->method }}</td>
                        <td class="px-5 py-3 text-slate-600">{{ $paymentLabels[$payment->status->value] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-5 py-8 text-center text-slate-400">لا دفعات</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ── تاريخ التعديلات: إثبات التصحيح ─────────────── --}}
    <div class="erp-card mb-4 overflow-hidden">
        <div class="border-b border-slate-100 bg-slate-50 px-5 py-3">
            <h2 class="text-sm font-bold text-slate-900">تاريخ التعديلات على البيانات الشخصية</h2>
            <p class="mt-1 text-xs text-slate-500">
                أسماء الحقول بلا قيمها: إظهار القيم القديمة يُعيد من جدول التدقيق ما مُحي من جدوله.
            </p>
        </div>

        <table class="w-full text-sm">
            <tbody class="divide-y divide-slate-50">
                @forelse($changes as $change)
                    <tr>
                        <td class="w-44 px-5 py-3 font-mono text-xs text-slate-500">{{ $change['at']?->format('Y/m/d H:i') }}</td>
                        <td class="w-32 px-5 py-3 text-xs text-slate-500">{{ $change['by'] }}</td>
                        <td class="px-5 py-3 text-slate-700">
                            {{ $change['event'] === 'created' ? 'أُدخلت: ' : 'عُدِّلت: ' }}{{ implode(' · ', $change['changed']) }}
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">لا تعديلات مسجَّلة</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ── الطلبات وما جرى عليها ──────────────────────── --}}
    <div class="erp-card mb-4 overflow-hidden">
        <div class="border-b border-slate-100 bg-slate-50 px-5 py-3">
            <h2 class="text-sm font-bold text-slate-900">طلبات المحو وما جرى عليها</h2>
        </div>

        <table class="w-full text-sm">
            <tbody class="divide-y divide-slate-50">
                @forelse($requests as $request)
                    <tr>
                        <td class="w-44 px-5 py-3 font-mono text-xs text-slate-500">{{ $request['at']?->format('Y/m/d H:i') }}</td>
                        <td class="w-28 px-5 py-3">
                            <span @class([
                                'rounded-lg px-2 py-1 text-xs font-bold',
                                'bg-emerald-50 text-emerald-700' => $request['event'] === 'anonymized',
                                'bg-amber-50 text-amber-800' => $request['event'] !== 'anonymized',
                            ])>{{ $request['outcome'] }}</span>
                        </td>
                        <td class="px-5 py-3 text-xs leading-relaxed text-slate-600">
                            {{ $request['reason'] ?? '—' }}
                            @if($request['note'])
                                <span class="block text-slate-400">ملاحظة الطلب: {{ $request['note'] }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="px-5 py-8 text-center text-slate-400">لا طلبات مسجَّلة</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- ── تسجيل طلب محو ──────────────────────────────── --}}
    @if(! $retention['anonymized_at'] && auth()->user()?->can('tenants.anonymize'))
        <div class="erp-card p-5">
            <h2 class="mb-2 text-sm font-bold text-slate-900">تسجيل طلب محو من صاحب البيانات</h2>
            <p class="mb-3 text-xs leading-relaxed text-slate-500">
                يُنفَّذ المحو إن انقضت المدة، ويُرفض بسببٍ مسجَّل إن لم تنقضِ — والرفض يُسجَّل
                في الجدول أعلاه بتاريخه وسببه. والمحو لا يُسترجع.
            </p>

            @if(! $confirmingErasure)
                <button wire:click="confirmErasure" class="erp-btn-danger text-xs">تسجيل طلب محو</button>
            @else
                <div class="rounded-xl border border-rose-200 bg-rose-50 p-4">
                    <label class="mb-1 block text-xs font-bold text-rose-900">ملاحظة على الطلب (اختيارية)</label>
                    <input type="text" wire:model="erasureNote" maxlength="255"
                           placeholder="مثال: طلب هاتفي بتاريخ…"
                           class="mb-3 w-full rounded-lg border border-rose-200 px-3 py-2 text-sm" />
                    <div class="flex gap-2">
                        <button wire:click="requestErasure" wire:loading.attr="disabled" class="erp-btn-danger text-xs">
                            <span wire:loading.remove wire:target="requestErasure">تنفيذ الطلب</span>
                            <span wire:loading wire:target="requestErasure">جارٍ…</span>
                        </button>
                        <button wire:click="cancelErasure" class="erp-btn-soft text-xs">تراجع</button>
                    </div>
                </div>
            @endif
        </div>
    @endif
</div>
