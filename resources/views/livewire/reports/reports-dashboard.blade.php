<div class="erp-container">
    <x-page-header title="التقارير" subtitle="ملخص مالي شامل — الوارد والصادر والصافي">
        <x-slot:actions>
            <div class="flex flex-wrap items-center gap-2">
                <select wire:model.live="propertyId" class="rounded-2xl border border-slate-200 px-3 py-2 text-sm">
                    <option value="">كل العقارات</option>
                    @foreach($properties as $p)
                        <option value="{{ $p->id }}">{{ $p->name }}</option>
                    @endforeach
                </select>
                <select wire:model.live="unitId" class="rounded-2xl border border-slate-200 px-3 py-2 text-sm">
                    <option value="">كل الوحدات</option>
                    @foreach($units as $unit)
                        <option value="{{ $unit->id }}">
                            {{ $unit->name }}
                            @if(! $propertyId)
                                - {{ $unit->property?->name }}
                            @endif
                        </option>
                    @endforeach
                </select>
                <input type="date" wire:model.live="dateFrom" class="rounded-2xl border border-slate-200 px-3 py-2 text-sm">
                <input type="date" wire:model.live="dateTo"   class="rounded-2xl border border-slate-200 px-3 py-2 text-sm">
                <div class="flex gap-2 border-r border-slate-200 pr-2 mr-1">
                    <button wire:click="exportExcel" class="rounded-2xl bg-rose-700 px-4 py-2 text-sm font-bold text-white hover:bg-rose-800 transition">
                        ⬇ Excel
                    </button>
                    <button wire:click="exportPdf" class="rounded-2xl border border-slate-200 bg-white px-4 py-2 text-sm font-bold text-slate-700 hover:bg-slate-50 transition">
                        ⬇ PDF
                    </button>
                </div>
            </div>
        </x-slot:actions>
    </x-page-header>

    {{-- تبويبات --}}
    <div class="mb-6 flex flex-wrap gap-2">
        @foreach([
            'net'         => '📊 الصافي',
            'income'      => '💰 الوارد',
            'outgoing'    => '💸 الصادر',
            'arrears'     => '⚠ المتأخرات',
            'occupancy'   => '🏠 الإشغال',
            'maintenance' => '🔧 الصيانة',
        ] as $tab => $label)
            <button wire:key="tab-btn-{{ $tab }}"
                wire:click="setTab('{{ $tab }}')"
                @class(['rounded-2xl px-5 py-2.5 text-sm font-bold transition',
                    'bg-rose-700 text-white shadow-sm'                                     => $activeTab === $tab,
                    'bg-white border border-slate-200 text-slate-600 hover:bg-slate-50'    => $activeTab !== $tab])>
                {{ $label }}
            </button>
        @endforeach
    </div>

    {{-- ───── تبويب الصافي ───── --}}
    @if($activeTab === 'net')
        <div class="space-y-6">
            <div class="grid gap-4 md:grid-cols-3">
                <div class="erp-card p-6 border-2 border-emerald-200 bg-emerald-50/50">
                    <div class="text-xs font-bold text-emerald-600 mb-3">💰 إجمالي الوارد</div>
                    <div class="text-3xl font-black text-emerald-700">{{ number_format($net['income_required'], 0) }}</div>
                    <div class="text-xs text-emerald-600 mt-1">شامل الضريبة · مدفوع: {{ number_format($net['income_paid'], 0) }} ر.س</div>
                    <div class="mt-2 text-xs text-emerald-700">
                        بدون الضريبة: <span class="font-black">{{ number_format($net['income_required'] - $net['income_vat'], 0) }}</span>
                        <span class="text-emerald-600">(ضريبة {{ number_format($net['income_vat'], 0) }})</span>
                    </div>
                    <div class="mt-2 text-xs text-emerald-600">نسبة التحصيل: <span class="font-black">{{ $net['income_rate'] }}%</span></div>
                </div>

                <div class="erp-card p-6 border-2 border-rose-200 bg-rose-50/50">
                    <div class="text-xs font-bold text-rose-600 mb-3">💸 إجمالي الصادر (ملاك)</div>
                    @if($net['outgoing_applies'])
                        <div class="text-3xl font-black text-rose-700">{{ number_format($net['outgoing_required'], 0) }}</div>
                        <div class="text-xs text-rose-600 mt-1">شامل الضريبة · مدفوع: {{ number_format($net['outgoing_paid'], 0) }} ر.س</div>
                        <div class="mt-2 text-xs text-rose-700">
                            بدون الضريبة: <span class="font-black">{{ number_format($net['outgoing_required'] - $net['outgoing_vat'], 0) }}</span>
                            <span class="text-rose-600">(ضريبة {{ number_format($net['outgoing_vat'], 0) }})</span>
                        </div>
                        @if($net['outgoing_overdue'] > 0)
                            <div class="mt-2 text-xs font-bold text-rose-700">⚠ متأخر: {{ number_format($net['outgoing_overdue'], 0) }} ر.س</div>
                        @endif
                    @else
                        <div class="text-3xl font-black text-slate-400">—</div>
                        <div class="mt-2 text-xs text-slate-500 leading-relaxed">
                            التزام المالك على مستوى العقار، فلا ينطبق عند الفلترة بوحدة أو مستأجر.
                        </div>
                    @endif
                </div>

                <div class="erp-card p-6 border-2 border-blue-200 bg-blue-50/50">
                    <div class="text-xs font-bold text-blue-600 mb-3">📊 الفرق بعد الضريبة</div>
                    @if($net['outgoing_applies'])
                        <div class="text-3xl font-black {{ $net['net_of_vat'] >= 0 ? 'text-blue-700' : 'text-rose-700' }}">
                            {{ number_format($net['net_of_vat'], 0) }}
                        </div>
                        <div class="text-xs text-blue-600 mt-1">شامل الضريبة: {{ number_format($net['net_required'], 0) }} ر.س</div>
                        <div class="mt-2 text-xs text-blue-600">
                            الهامش: <span class="font-black">{{ $net['net_margin'] !== null ? $net['net_margin'].'%' : '—' }}</span>
                            <span class="block text-blue-500 mt-0.5">قبل الصيانة والمصاريف الإدارية</span>
                        </div>
                    @else
                        <div class="text-3xl font-black text-slate-400">—</div>
                        <div class="mt-2 text-xs text-slate-500 leading-relaxed">
                            غير معرَّف بلا صادر — أزل فلتر الوحدة أو المستأجر.
                        </div>
                    @endif
                </div>
            </div>

            @if(count($netByProperty) > 0)
            <div class="erp-card overflow-hidden">
                <div class="border-b border-slate-100 px-6 py-4">
                    <h3 class="font-bold text-slate-900">الصافي حسب العقار</h3>
                </div>
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-right text-xs font-bold text-slate-500">
                        <tr>
                            <th class="px-5 py-3">العقار</th>
                            <th class="px-5 py-3">نوع الملكية</th>
                            <th class="px-5 py-3">
                                الوارد المحصّل
                                <span class="block font-normal text-slate-400">من مستحقات الفترة</span>
                            </th>
                            <th class="px-5 py-3">
                                الصادر المدفوع
                                <span class="block font-normal text-slate-400">من مستحقات الفترة</span>
                            </th>
                            <th class="px-5 py-3">
                                الفرق
                                <span class="block font-normal text-slate-400">قبل المصاريف والضريبة</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach($netByProperty as $row)
                            <tr wire:key="net-prop-{{ $row['property_id'] }}" class="hover:bg-slate-50">
                                <td class="px-5 py-4 font-bold text-slate-900">{{ $row['property_name'] }}</td>
                                <td class="px-5 py-4">
                                    @if($row['is_leased'])
                                        <span class="rounded-full bg-purple-50 px-3 py-1 text-xs font-bold text-purple-700">مستأجر · {{ $row['owner_name'] }}</span>
                                    @else
                                        <span class="rounded-full bg-emerald-50 px-3 py-1 text-xs font-bold text-emerald-700">ملك</span>
                                    @endif
                                </td>
                                <td class="px-5 py-4 font-bold text-emerald-700">{{ number_format($row['income_paid'], 0) }} ر.س</td>
                                <td class="px-5 py-4 font-bold text-rose-600">{{ number_format($row['outgoing_paid'], 0) }} ر.س</td>
                                <td class="px-5 py-4 font-black text-lg {{ $row['net'] >= 0 ? 'text-blue-700' : 'text-rose-700' }}">
                                    {{ number_format($row['net'], 0) }} ر.س
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
        </div>

    {{-- ───── تبويب الوارد ───── --}}
    @elseif($activeTab === 'income')
        <div class="space-y-4">
            {{-- أساس كل رقم مكتوب تحته (DEC-01): «المحصّل» وحده كان يُقرأ
                 استحقاقاً في الشاشة ونقداً في التصدير --}}
            <div class="rounded-2xl border border-slate-200 bg-slate-50 p-3 text-xs leading-relaxed text-slate-600">
                <b>أساسان مختلفان، وكلاهما صحيح.</b>
                <b>أساس الاستحقاق</b> يقيس ما استُحق في الفترة بتاريخ استحقاق القسط.
                و<b>الأساس النقدي</b> يقيس ما دخل الحساب فيها بتاريخ سداد الدفعة.
                فدفعةٌ في يونيو عن قسط يناير يراها النقدي في يونيو ويراها الاستحقاق في يناير.
            </div>

            <div class="grid gap-4 md:grid-cols-5">
                <div class="erp-card p-5 text-center">
                    <div class="text-xs text-slate-500">المستحق في الفترة</div>
                    <div class="text-2xl font-black text-slate-900 mt-1">{{ number_format($income['required'], 0) }}</div>
                    <div class="text-xs text-slate-400">ر.س · أساس استحقاق</div>
                </div>
                <div class="erp-card p-5 text-center">
                    <div class="text-xs text-slate-500">المحصّل من مستحق الفترة</div>
                    <div class="text-2xl font-black text-emerald-700 mt-1">{{ number_format($income['accrual_collected'], 0) }}</div>
                    <div class="text-xs text-slate-400">ر.س · أساس استحقاق</div>
                </div>
                <div class="erp-card p-5 text-center">
                    <div class="text-xs text-slate-500">النقد الوارد في الفترة</div>
                    <div class="text-2xl font-black text-sky-700 mt-1">{{ number_format($income['cash_received'], 0) }}</div>
                    <div class="text-xs text-slate-400">ر.س · أساس نقدي</div>
                </div>
                <div class="erp-card p-5 text-center">
                    <div class="text-xs text-slate-500">المتبقي من مستحق الفترة</div>
                    <div class="text-2xl font-black text-rose-600 mt-1">{{ number_format($income['remaining'], 0) }}</div>
                    <div class="text-xs text-slate-400">ر.س · أساس استحقاق</div>
                </div>
                <div class="erp-card p-5 text-center">
                    <div class="text-xs text-slate-500">نسبة التحصيل</div>
                    <div class="text-2xl font-black text-blue-700 mt-1">{{ $income['collection_rate'] }}</div>
                    <div class="text-xs text-slate-400">% · أساس استحقاق</div>
                </div>
            </div>
            <div class="erp-card p-5">
                <div class="mb-2 flex justify-between text-sm font-bold">
                    <span>نسبة التحصيل</span><span>{{ $income['collection_rate'] }}%</span>
                </div>
                <div class="h-3 rounded-full bg-slate-100">
                    <div class="h-3 rounded-full bg-emerald-500 transition-all" style="width:{{ min($income['collection_rate'], 100) }}%"></div>
                </div>
            </div>
        </div>

    {{-- ───── تبويب الصادر ───── --}}
    @elseif($activeTab === 'outgoing')
        <div class="space-y-4">
            <div class="grid gap-4 md:grid-cols-4">
                <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">المستحق للملاك</div><div class="text-2xl font-black text-slate-900 mt-1">{{ number_format($outgoing['required'], 0) }}</div><div class="text-xs text-slate-400">ر.س</div></div>
                <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">المدفوع</div><div class="text-2xl font-black text-emerald-700 mt-1">{{ number_format($outgoing['paid'], 0) }}</div><div class="text-xs text-slate-400">ر.س</div></div>
                <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">المتبقي</div><div class="text-2xl font-black text-rose-600 mt-1">{{ number_format($outgoing['remaining'], 0) }}</div><div class="text-xs text-slate-400">ر.س</div></div>
                <div class="erp-card p-5 text-center"><div class="text-xs text-rose-600 font-bold">متأخر</div><div class="text-2xl font-black text-rose-700 mt-1">{{ number_format($outgoing['overdue'], 0) }}</div><div class="text-xs text-slate-400">ر.س</div></div>
            </div>
            @if(count(array_filter($netByProperty, fn($r) => $r['is_leased'])) > 0)
            <div class="erp-card overflow-hidden">
                <div class="border-b border-slate-100 px-6 py-4"><h3 class="font-bold">دفعات الملاك حسب العقار</h3></div>
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 text-right text-xs font-bold text-slate-500">
                        <tr>
                            <th class="px-5 py-3">العقار</th>
                            <th class="px-5 py-3">المالك</th>
                            <th class="px-5 py-3">المستحق</th>
                            <th class="px-5 py-3">المدفوع</th>
                            <th class="px-5 py-3">المتبقي</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-50">
                        @foreach(array_filter($netByProperty, fn($r) => $r['is_leased']) as $row)
                            <tr wire:key="out-prop-{{ $row['property_id'] }}" class="hover:bg-slate-50">
                                <td class="px-5 py-4 font-bold text-slate-900">{{ $row['property_name'] }}</td>
                                <td class="px-5 py-4 text-slate-600">{{ $row['owner_name'] }}</td>
                                <td class="px-5 py-4 text-slate-700">{{ number_format($row['outgoing_required'] ?? 0, 0) }} ر.س</td>
                                <td class="px-5 py-4 font-bold text-emerald-700">{{ number_format($row['outgoing_paid'], 0) }} ر.س</td>
                                <td class="px-5 py-4 font-bold {{ ($row['outgoing_remaining'] ?? 0) > 0 ? 'text-rose-600' : 'text-slate-400' }}">
                                    {{ number_format($row['outgoing_remaining'] ?? 0, 0) }} ر.س
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @else
                <div class="erp-card p-12 text-center text-slate-400">لا توجد عقارات مستأجرة من ملاك</div>
            @endif
        </div>

    {{-- ───── تبويب المتأخرات ───── --}}
    @elseif($activeTab === 'arrears')
        {{-- ملخص التقادم — مفصول بين المدين والدائن.
             لا تُجمع الذمم المدينة (أصل) مع الدائنة (التزام) في رقم واحد. --}}
        @php
            $agingBuckets = ['0_30' => '0-30 يوم', '31_60' => '31-60 يوم', '61_90' => '61-90 يوم', '90_plus' => '+90 يوم'];
            $agingSides = [
                'tenant' => [
                    'title' => 'متأخرات المستأجرين', 'note' => 'مستحق لنا — ذمم مدينة',
                    'ring' => 'ring-rose-200', 'head' => 'text-rose-800', 'value' => 'text-rose-600',
                ],
                'owner' => [
                    'title' => 'مستحقات الملاك', 'note' => 'مستحق علينا — ذمم دائنة',
                    'ring' => 'ring-amber-200', 'head' => 'text-amber-800', 'value' => 'text-amber-600',
                ],
            ];
        @endphp

        <div class="space-y-4">
            @foreach($agingSides as $side => $cfg)
                <div wire:key="aging-{{ $side }}" class="rounded-3xl bg-white p-5 shadow-sm ring-1 {{ $cfg['ring'] }}">
                    <div class="mb-4 flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <h3 class="font-bold {{ $cfg['head'] }}">{{ $cfg['title'] }}</h3>
                            <p class="mt-0.5 text-xs text-slate-500">{{ $cfg['note'] }}</p>
                        </div>
                        <span class="text-lg font-black {{ $cfg['value'] }}">
                            @if($side === 'owner' && ! $arrearsAging['owner_applies'])
                                <span class="text-slate-400">—</span>
                            @else
                                {{ number_format($arrearsAging[$side]['total'], 2) }} ر.س
                            @endif
                        </span>
                    </div>

                    @if($side === 'owner' && ! $arrearsAging['owner_applies'])
                        <p class="rounded-2xl bg-slate-50 px-4 py-5 text-center text-xs text-slate-500 leading-relaxed">
                            التزام المالك على مستوى العقار، فلا ينطبق عند الفلترة بوحدة أو مستأجر.
                            <span class="block mt-1 text-slate-400">الصفر هنا كان يُقرأ كـ«لا مستحقات» وهو غير صحيح.</span>
                        </p>
                    @else
                    <div class="grid gap-3 md:grid-cols-4">
                        @foreach($agingBuckets as $key => $label)
                            <div class="rounded-2xl bg-slate-50 p-4 text-center">
                                <div class="text-xs text-slate-500">{{ $label }}</div>
                                <div class="mt-1 text-xl font-black {{ $arrearsAging[$side][$key] > 0 ? $cfg['value'] : 'text-slate-400' }}">
                                    {{ number_format($arrearsAging[$side][$key], 0) }}
                                </div>
                                <div class="text-xs text-slate-400">ر.س</div>
                            </div>
                        @endforeach
                    </div>
                    @endif
                </div>
            @endforeach
        </div>

        {{-- جدول تفصيلي للمتأخرات --}}
        <div class="erp-card mt-4 overflow-hidden">
            <div class="flex items-center justify-between px-6 py-4 border-b border-slate-100">
                <h3 class="font-bold text-slate-800">
                    👤 دفعات المستأجرين المتأخرة
                    <span class="mr-2 rounded-full bg-rose-100 px-2.5 py-0.5 text-xs font-bold text-rose-700">
                        {{ count($arrearsOverdue) }} دفعة
                    </span>
                </h3>
                @php $archivedCount = count(array_filter(array_column($arrearsOverdue, 'is_archived'))); @endphp
                <span class="text-sm font-bold text-rose-700">
                    الإجمالي: {{ number_format(array_sum(array_column($arrearsOverdue, 'remaining')), 2) }} ر.س
                    @if($archivedCount)
                        <span class="font-semibold text-slate-500">— منها {{ $archivedCount }} على عقودٍ مؤرشفة</span>
                    @endif
                </span>
            </div>

            @if(count($arrearsOverdue) === 0)
                <div class="px-6 py-10 text-center text-sm text-slate-400">لا توجد متأخرات ✓</div>
            @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-rose-50 text-right text-xs font-bold text-rose-800">
                        <tr>
                            <th class="px-5 py-3">المستأجر</th>
                            <th class="px-5 py-3">العقار / الوحدة</th>
                            <th class="px-5 py-3">تاريخ الاستحقاق</th>
                            <th class="px-5 py-3">أيام التأخير</th>
                            <th class="px-5 py-3">الإجمالي</th>
                            <th class="px-5 py-3">المدفوع</th>
                            <th class="px-5 py-3 text-rose-900">المتبقي</th>
                            <th class="px-5 py-3">ملاحظات</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($arrearsOverdue as $row)
                        @php
                            $days = $row['days_overdue'];
                            $agingClass = match(true) {
                                $days > 90 => 'text-rose-900 font-black',
                                $days > 60 => 'text-rose-700 font-bold',
                                $days > 30 => 'text-orange-600 font-semibold',
                                default    => 'text-amber-600',
                            };
                        @endphp
                        <tr class="hover:bg-slate-50 transition-colors">
                            <td class="px-5 py-3.5 font-semibold text-slate-800">
                                {{ $row['tenant'] ?? '—' }}
                                @if($row['is_archived'])
                                    {{-- الدين باقٍ وإن أُرشف عقده (DEC-02)، فالعلامة تمنع قراءته ديناً على عقدٍ قائم --}}
                                    <span class="mr-1.5 rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-bold text-slate-600"
                                          title="العقد أو وحدته أو عقاره مؤرشف — الدين قائم محاسبياً">مؤرشف</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-slate-600">
                                {{ $row['property'] ?? '—' }}
                                @if($row['unit'])
                                    <span class="text-slate-400"> / {{ $row['unit'] }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-slate-700">
                                {{ $row['due_date'] instanceof \Carbon\Carbon ? $row['due_date']->format('Y/m/d') : $row['due_date'] }}
                            </td>
                            <td class="px-5 py-3.5">
                                <span class="{{ $agingClass }}">{{ $days }} يوم</span>
                            </td>
                            <td class="px-5 py-3.5 text-slate-700">{{ number_format($row['total_amount'], 2) }}</td>
                            <td class="px-5 py-3.5 text-emerald-700 font-semibold">{{ number_format($row['paid'], 2) }}</td>
                            <td class="px-5 py-3.5 font-black text-rose-700">{{ number_format($row['remaining'], 2) }}</td>
                            <td class="px-5 py-3.5 max-w-xs">
                                @if($row['notes'])
                                    <div class="flex items-start gap-1.5">
                                        <span class="mt-0.5 text-amber-500">📝</span>
                                        <span class="text-xs text-slate-600 leading-relaxed">{{ $row['notes'] }}</span>
                                    </div>
                                @else
                                    <span class="text-slate-300 text-xs">—</span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-rose-50 text-sm font-bold border-t-2 border-rose-200">
                        <tr>
                            <td colspan="4" class="px-5 py-3 text-slate-700">الإجمالي</td>
                            <td class="px-5 py-3 text-slate-800">{{ number_format(array_sum(array_column($arrearsOverdue, 'total_amount')), 2) }}</td>
                            <td class="px-5 py-3 text-emerald-700">{{ number_format(array_sum(array_column($arrearsOverdue, 'paid')), 2) }}</td>
                            <td class="px-5 py-3 text-rose-700">{{ number_format(array_sum(array_column($arrearsOverdue, 'remaining')), 2) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            @endif
        </div>

        {{-- جدول تفصيلي — دفعات الملاك المتأخرة --}}
        <div class="erp-card mt-4 overflow-hidden">
            <div class="flex items-center justify-between px-6 py-4 border-b border-slate-100">
                <h3 class="font-bold text-slate-800">
                    🏢 دفعات الملاك المتأخرة
                    <span class="mr-2 rounded-full bg-orange-100 px-2.5 py-0.5 text-xs font-bold text-orange-700">
                        {{ count($arrearsOwnerOverdue) }} دفعة
                    </span>
                </h3>
                @php $archivedOwnerCount = count(array_filter(array_column($arrearsOwnerOverdue, 'is_archived'))); @endphp
                <span class="text-sm font-bold text-orange-700">
                    الإجمالي: {{ number_format(array_sum(array_column($arrearsOwnerOverdue, 'remaining')), 2) }} ر.س
                    @if($archivedOwnerCount)
                        <span class="font-semibold text-slate-500">— منها {{ $archivedOwnerCount }} على عقودٍ مؤرشفة</span>
                    @endif
                </span>
            </div>

            @if(count($arrearsOwnerOverdue) === 0)
                <div class="px-6 py-10 text-center text-sm text-slate-400">لا توجد متأخرات على الملاك ✓</div>
            @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="bg-orange-50 text-right text-xs font-bold text-orange-800">
                        <tr>
                            <th class="px-5 py-3">المالك</th>
                            <th class="px-5 py-3">العقار</th>
                            <th class="px-5 py-3">تاريخ الاستحقاق</th>
                            <th class="px-5 py-3">أيام التأخير</th>
                            <th class="px-5 py-3">الإجمالي</th>
                            <th class="px-5 py-3">المدفوع</th>
                            <th class="px-5 py-3 text-orange-900">المتبقي</th>
                            <th class="px-5 py-3">ملاحظات</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach($arrearsOwnerOverdue as $row)
                        @php
                            $days = $row['days_overdue'];
                            $agingClass = match(true) {
                                $days > 90 => 'text-rose-900 font-black',
                                $days > 60 => 'text-rose-700 font-bold',
                                $days > 30 => 'text-orange-600 font-semibold',
                                default    => 'text-amber-600',
                            };
                        @endphp
                        <tr class="hover:bg-slate-50 transition-colors">
                            <td class="px-5 py-3.5 font-semibold text-slate-800">
                                {{ $row['owner'] ?? '—' }}
                                @if($row['is_archived'])
                                    <span class="mr-1.5 rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-bold text-slate-600"
                                          title="عقد المالك أو عقاره مؤرشف — الالتزام قائم محاسبياً">مؤرشف</span>
                                @endif
                            </td>
                            <td class="px-5 py-3.5 text-slate-600">{{ $row['property'] ?? '—' }}</td>
                            <td class="px-5 py-3.5 text-slate-700">
                                {{ $row['due_date'] instanceof \Carbon\Carbon ? $row['due_date']->format('Y/m/d') : $row['due_date'] }}
                            </td>
                            <td class="px-5 py-3.5">
                                <span class="{{ $agingClass }}">{{ $days }} يوم</span>
                            </td>
                            <td class="px-5 py-3.5 text-slate-700">{{ number_format($row['total_amount'], 2) }}</td>
                            <td class="px-5 py-3.5 text-emerald-700 font-semibold">{{ number_format($row['paid'], 2) }}</td>
                            <td class="px-5 py-3.5 font-black text-orange-700">{{ number_format($row['remaining'], 2) }}</td>
                            <td class="px-5 py-3.5 max-w-xs">
                                @if($row['notes'])
                                    <div class="flex items-start gap-1.5">
                                        <span class="mt-0.5 text-amber-500">📝</span>
                                        <span class="text-xs text-slate-600 leading-relaxed">{{ $row['notes'] }}</span>
                                    </div>
                                @else
                                    <span class="text-slate-300 text-xs">—</span>
                                @endif
                            </td>
                        </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="bg-orange-50 text-sm font-bold border-t-2 border-orange-200">
                        <tr>
                            <td colspan="4" class="px-5 py-3 text-slate-700">الإجمالي</td>
                            <td class="px-5 py-3 text-slate-800">{{ number_format(array_sum(array_column($arrearsOwnerOverdue, 'total_amount')), 2) }}</td>
                            <td class="px-5 py-3 text-emerald-700">{{ number_format(array_sum(array_column($arrearsOwnerOverdue, 'paid')), 2) }}</td>
                            <td class="px-5 py-3 text-orange-700">{{ number_format(array_sum(array_column($arrearsOwnerOverdue, 'remaining')), 2) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            @endif
        </div>

    {{-- ───── تبويب الإشغال ───── --}}
    @elseif($activeTab === 'occupancy')
        <div class="grid gap-4 md:grid-cols-4">
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">إجمالي الوحدات</div><div class="text-2xl font-black mt-1">{{ $occupancy['total_units'] }}</div></div>
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">مؤجرة</div><div class="text-2xl font-black text-emerald-700 mt-1">{{ $occupancy['rented_units'] }}</div></div>
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">شاغرة</div><div class="text-2xl font-black text-amber-600 mt-1">{{ $occupancy['vacant_units'] }}</div></div>
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">نسبة الإشغال</div><div class="text-2xl font-black text-blue-700 mt-1">{{ $occupancy['occupancy_rate'] }}%</div></div>
        </div>

    {{-- ───── تبويب الصيانة ───── --}}
    @elseif($activeTab === 'maintenance')
        <div class="grid gap-4 md:grid-cols-4">
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">إجمالي الطلبات</div><div class="text-2xl font-black mt-1">{{ $maintenance['total_requests'] }}</div></div>
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">مفتوحة</div><div class="text-2xl font-black text-amber-600 mt-1">{{ $maintenance['open_requests'] }}</div></div>
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">مكتملة</div><div class="text-2xl font-black text-emerald-700 mt-1">{{ $maintenance['completed_requests'] }}</div></div>
            <div class="erp-card p-5 text-center"><div class="text-xs text-slate-500">إجمالي التكلفة</div><div class="text-2xl font-black mt-1">{{ number_format($maintenance['total_cost'], 0) }}</div><div class="text-xs text-slate-400">ر.س</div></div>
        </div>
    @endif
</div>
