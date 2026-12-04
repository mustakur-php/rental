<div class="erp-container">
    <x-page-header title="الأرشيف" subtitle="العناصر المعطلة والمخفية من الواجهات اليومية" />

    <div class="mb-6 flex flex-wrap gap-2">
        @foreach([
            'properties' => 'العقارات',
            'units' => 'الوحدات',
            'tenants' => 'المستأجرين',
            'contracts' => 'العقود',
            'retention' => 'مستحقّ لمحو البيانات',
        ] as $key => $label)
            <button
                wire:click="setTab('{{ $key }}')"
                @class([
                    'rounded-2xl px-5 py-2.5 text-sm font-bold transition',
                    'bg-rose-700 text-white shadow-sm' => $tab === $key,
                    'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50' => $tab !== $key,
                ])
            >
                {{ $label }}
            </button>
        @endforeach
    </div>

    {{-- تبويب الاحتفاظ بالبيانات (CMP-01): جدوله وأفعاله مختلفة، فهو منفصل --}}
    @if($tab === 'retention')
    <div class="mb-4 rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-relaxed text-amber-900">
        <b>سياسة الاحتفاظ.</b>
        مستأجرٌ لا عقد نشط له وانقضت {{ $retentionYears }} سنوات على انتهاء آخر عقد له
        تصبح معرّفاته الشخصية مستحقّةً للمحو: رقم الهوية وتاريخ الميلاد والجوال
        والبريد والعنوان. <b>السجل المالي والعقود لا تُمَسّ</b> — مدة حفظها نظامية
        وأطول، ولا يمكن حذف المستأجر نفسه أصلاً لأن سجلّه المالي يرتبط به.
        والمحو لا يُسترجع.
    </div>

    <div class="erp-card overflow-hidden">
        <table class="w-full text-sm">
            <thead class="border-b border-slate-100 bg-slate-50 text-right text-xs font-bold text-slate-500">
                <tr>
                    <th class="px-5 py-3">المستأجر</th>
                    <th class="px-5 py-3">الكود</th>
                    <th class="px-5 py-3">العقود</th>
                    <th class="px-5 py-3">البيانات المستحقّة للمحو</th>
                    <th class="px-5 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @forelse($dueForErasure as $tenant)
                    <tr class="hover:bg-slate-50">
                        <td class="px-5 py-4 font-bold text-slate-900">{{ $tenant->name }}</td>
                        <td class="px-5 py-4 font-mono text-xs text-slate-500">{{ $tenant->code }}</td>
                        <td class="px-5 py-4 text-slate-600">{{ $tenant->contracts_count }}</td>
                        <td class="px-5 py-4 text-slate-500">
                            @php
                                $held = collect([
                                    'رقم الهوية' => $tenant->national_id,
                                    'تاريخ الميلاد' => $tenant->birth_date,
                                    'الجوال' => $tenant->mobile,
                                    'البريد' => $tenant->email,
                                    'العنوان' => $tenant->address,
                                ])->filter()->keys();
                            @endphp
                            {{ $held->isEmpty() ? 'لا شيء مخزَّن' : $held->implode(' · ') }}
                        </td>
                        <td class="px-5 py-4 text-left">
                            @if(auth()->user()?->can('tenants.anonymize'))
                                @if($anonymizingTenantId === $tenant->id)
                                    <div class="flex items-center justify-end gap-2">
                                        <span class="text-xs font-bold text-rose-700">متأكد؟ لا رجعة.</span>
                                        <button wire:click="anonymizeTenant" wire:loading.attr="disabled" class="erp-btn-danger text-xs">
                                            نعم، امحُ
                                        </button>
                                        <button wire:click="$set('anonymizingTenantId', null)" class="erp-btn-soft text-xs">
                                            تراجع
                                        </button>
                                    </div>
                                @else
                                    <button wire:click="confirmAnonymize({{ $tenant->id }})" class="erp-btn-danger text-xs">
                                        محو المعرّفات
                                    </button>
                                @endif
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-5 py-12 text-center text-slate-400">
                            لا مستأجر مستحقّ للمحو الآن
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @else
    <div class="erp-card overflow-hidden">
        <table class="w-full text-sm">
            <thead class="border-b border-slate-100 bg-slate-50 text-right text-xs font-bold text-slate-500">
                <tr>
                    <th class="px-5 py-3">الاسم</th>
                    <th class="px-5 py-3">التفاصيل</th>
                    <th class="px-5 py-3">تاريخ الأرشفة</th>
                    <th class="px-5 py-3">السبب</th>
                    <th class="px-5 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-50">
                @php
                    $items = match ($tab) {
                        'properties' => $properties,
                        'units' => $units,
                        'tenants' => $tenants,
                        'contracts' => $contracts,
                    };
                @endphp

                @forelse($items as $item)
                    @php
                        $type = match ($tab) {
                            'properties' => 'property',
                            'units' => 'unit',
                            'tenants' => 'tenant',
                            'contracts' => 'contract',
                        };
                        $name = match ($tab) {
                            'contracts' => $item->code,
                            default => $item->name,
                        };
                        $details = match ($tab) {
                            'properties' => trim(($item->city ?? '') . ' - ' . ($item->district ?? ''), ' -'),
                            'units' => ($item->property?->name ?? 'عقار مؤرشف') . ' / ' . ($item->internal_number ?? ''),
                            'tenants' => ($item->contracts_count ?? 0) . ' عقد',
                            'contracts' => ($item->tenant?->name ?? 'مستأجر مؤرشف') . ' / ' . ($item->unit?->name ?? 'وحدة مؤرشفة'),
                        };
                    @endphp
                    <tr class="hover:bg-slate-50">
                        <td class="px-5 py-4 font-bold text-slate-900">{{ $name }}</td>
                        <td class="px-5 py-4 text-slate-600">{{ $details ?: '—' }}</td>
                        <td class="px-5 py-4 text-slate-500">{{ $item->archived_at?->format('Y/m/d H:i') }}</td>
                        <td class="px-5 py-4 text-slate-500">{{ $item->archived_reason ?? '—' }}</td>
                        <td class="px-5 py-4 text-left">
                            @php
                                $restorePermission = match($type) {
                                    'property' => 'properties.archive',
                                    'unit'     => 'units.archive',
                                    'tenant'   => 'tenants.archive',
                                    'contract' => 'contracts.terminate',
                                    default    => null,
                                };
                            @endphp
                            @if($restorePermission && auth()->user()?->can($restorePermission))
                            <button wire:click="restore('{{ $type }}', {{ $item->id }})" class="erp-btn-primary text-xs">
                                إعادة تفعيل
                            </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-5 py-12 text-center text-slate-400">لا توجد عناصر مؤرشفة هنا</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @endif
</div>
