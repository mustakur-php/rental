<div class="erp-container space-y-6">

    {{-- رأس الصفحة --}}
    <div class="erp-card p-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-3xl font-black text-slate-900">أجهزتي</h1>
                <p class="mt-1 text-sm text-slate-500">
                    الأجهزة التي سجّلت الدخول إلى التطبيق بحسابك. أبطل ما لم يعد لك.
                </p>
            </div>

            @if($tokens->isNotEmpty())
                <button wire:click="revokeAll"
                    wire:confirm="سيُبطل هذا كل الأجهزة المسجّلة ({{ $tokens->count() }})، وسيحتاج كل جهاز إلى تسجيل دخول جديد. هل تريد المتابعة؟"
                    class="rounded-2xl border border-rose-200 px-4 py-2.5 text-sm font-bold text-rose-700 transition hover:bg-rose-50">
                    إبطال كل الأجهزة
                </button>
            @endif
        </div>
    </div>

    {{-- ملاحظة: جلسة المتصفح ليست رمزاً، فإبطال الأجهزة لا يُخرجك من هنا --}}
    <div class="rounded-2xl border border-sky-100 bg-sky-50 px-5 py-4 text-sm text-sky-900">
        إبطال الأجهزة لا يُخرجك من هذه الصفحة: جلسة المتصفح ليست رمزاً من هذه الرموز.
        ويبقى كل جهاز قادراً على العودة بتسجيل دخولٍ جديد بكلمة مرورك — فإن كانت كلمة
        المرور نفسها مكشوفة فغيّرها، لأن الإبطال وحده لا يكفي.
    </div>

    {{-- جدول الأجهزة --}}
    <div class="erp-card overflow-hidden">
        <table class="w-full text-right text-sm">
            <thead class="border-b border-slate-100 bg-slate-50 text-xs font-bold text-slate-500">
                <tr>
                    <th class="px-5 py-3">الجهاز</th>
                    <th class="px-5 py-3">القدرات</th>
                    <th class="px-5 py-3">آخر استعمال</th>
                    <th class="hidden px-5 py-3 md:table-cell">أُصدر</th>
                    <th class="px-5 py-3">ينتهي</th>
                    <th class="px-5 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
                @forelse($tokens as $token)
                    <tr class="transition hover:bg-slate-50 {{ $token->is_expired ? 'bg-slate-50/60' : '' }}">

                        {{-- الجهاز --}}
                        <td class="px-5 py-4">
                            <div class="font-bold text-slate-900">{{ $token->name }}</div>
                            @if($token->is_expired)
                                <span class="mt-1 inline-block rounded bg-slate-200 px-1.5 py-0.5 text-[10px] font-bold text-slate-600"
                                      title="الرمز انتهى ولم يَعُد يعمل — إبطاله تنظيفٌ لا حماية">منتهٍ</span>
                            @endif
                        </td>

                        {{-- القدرات --}}
                        <td class="px-5 py-4">
                            @php $abilities = $token->abilities ?? []; @endphp

                            @if($token->is_read_only)
                                <span class="rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-bold text-emerald-700"
                                      title="{{ implode(' · ', $abilities) }}">
                                    قراءة فقط ({{ count($abilities) }})
                                </span>
                            @else
                                <span class="rounded-full bg-amber-50 px-2.5 py-1 text-xs font-bold text-amber-700"
                                      title="{{ implode(' · ', $abilities) }}">
                                    {{ $this->countAbilities(count($abilities)) }}
                                </span>
                            @endif

                            @if(count($token->stale_abilities))
                                <div class="mt-1.5 text-[11px] font-semibold text-slate-500"
                                     title="{{ implode(' · ', $token->stale_abilities) }}">
                                    {{ $this->staleNote(count($token->stale_abilities)) }}
                                </div>
                            @endif
                        </td>

                        {{-- آخر استعمال --}}
                        <td class="whitespace-nowrap px-5 py-4 text-slate-600">
                            @if($token->last_used_at)
                                {{-- locale('ar') صراحةً: APP_LOCALE=en في هذا النظام، و diffForHumans
                                     بلا تحديد تطبع «2 hours ago» وسط جدولٍ عربي من اليمين لليسار --}}
                                <span title="{{ $token->last_used_at->format('Y-m-d H:i') }}">
                                    {{ $token->last_used_at->locale('ar')->diffForHumans() }}
                                </span>
                            @else
                                <span class="text-slate-400" title="أُصدر الرمز ولم يُستعمل في أي طلب بعد">لم يُستعمل</span>
                            @endif
                        </td>

                        {{-- أُصدر --}}
                        <td class="hidden whitespace-nowrap px-5 py-4 text-slate-600 md:table-cell">
                            {{ $token->created_at?->format('Y-m-d') }}
                        </td>

                        {{-- ينتهي --}}
                        <td class="whitespace-nowrap px-5 py-4 text-slate-600">
                            {{ $token->expires_at?->format('Y-m-d') ?? '—' }}
                        </td>

                        {{-- الإبطال --}}
                        <td class="px-5 py-4">
                            <button wire:click="revoke({{ $token->id }})"
                                wire:confirm="إبطال «{{ $token->name }}»؟ سيحتاج هذا الجهاز إلى تسجيل دخول جديد."
                                class="erp-btn-soft text-xs text-rose-700">
                                إبطال
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-5 py-12 text-center text-slate-500">
                            <div class="font-bold text-slate-700">لا أجهزة مسجّلة</div>
                            <p class="mt-1 text-sm">
                                يظهر الجهاز هنا بعد أن يسجّل الدخول إلى تطبيق الموظفين بحسابك.
                            </p>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
