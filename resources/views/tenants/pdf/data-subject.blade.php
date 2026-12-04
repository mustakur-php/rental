<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <style>
        * { font-family: 'cairo', sans-serif; box-sizing: border-box; }
        body { font-size: 11px; color: #1e293b; margin: 0; padding: 20px; direction: rtl; text-align: right; }
        h1 { font-size: 16px; font-weight: bold; margin-bottom: 4px; }
        h2 { font-size: 12px; font-weight: bold; margin: 18px 0 6px; padding-bottom: 3px; border-bottom: 1px solid #cbd5e1; }
        .meta { font-size: 9px; color: #64748b; margin-bottom: 14px; }
        .basis { font-size: 10px; color: #475569; background: #f8fafc; border: 1px solid #e2e8f0; padding: 8px 10px; }
        table { width: 100%; border-collapse: collapse; margin-top: 6px; }
        th { background: #0f172a; color: #fff; padding: 7px 9px; font-size: 10px; border: 1px solid #0f172a; text-align: right; }
        td { padding: 6px 9px; border: 1px solid #e2e8f0; font-size: 10px; text-align: right; }
        tr:nth-child(even) td { background: #f8fafc; }
        .label { width: 30%; background: #f1f5f9; font-weight: bold; color: #475569; }
        .empty { font-size: 10px; color: #94a3b8; padding: 8px 0; }
        .footer { margin-top: 22px; font-size: 9px; color: #94a3b8; text-align: center; }
    </style>
</head>
<body>
@php
    $contractLabels = ['active' => 'نشط', 'ended' => 'منتهي', 'early_ended' => 'منتهي مبكراً', 'cancelled' => 'ملغي', 'renewed' => 'مجدد', 'draft' => 'مسودة'];
    $paymentLabels  = ['registered' => 'مسجلة', 'reversed' => 'مصححة', 'reversal' => 'قيد تصحيح'];
    $methodLabels   = ['bank_transfer' => 'حوالة بنكية', 'cash' => 'نقدا', 'cheque' => 'شيك', 'other' => 'اخرى'];
@endphp

    <h1>نسخة بيانات صاحب البيانات</h1>
    <div class="meta">
        {{ $tenant->name }} · {{ $tenant->code }} ·
        أُصدرت {{ $issued_at->format('Y/m/d H:i') }}
    </div>

    <div class="basis">
        @if($retention['anonymized_at'])
            مُحيت المعرّفات الشخصية في {{ $retention['anonymized_at'] }}. ما يلي هو السجل المالي والعقود،
            ومدة حفظها نظامية وأطول.
        @else
            {{ $retention['basis'] }}
            @if($retention['eligible_from'])
                &nbsp;·&nbsp; تاريخ استحقاق المحو: {{ $retention['eligible_from'] }}
            @endif
        @endif
    </div>

    <h2>البيانات الشخصية المحفوظة</h2>
    @if(empty($personal))
        <div class="empty">لا بيانات شخصية محفوظة.</div>
    @else
        <table>
            @foreach($personal as $label => $value)
                <tr>
                    <td class="label">{{ $label }}</td>
                    <td>{{ $value }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    <h2>العقود ({{ $contracts->count() }})</h2>
    @if($contracts->isEmpty())
        <div class="empty">لا عقود.</div>
    @else
        <table>
            <thead>
                <tr>
                    <th>الكود</th><th>الوحدة</th><th>من</th><th>إلى</th><th>الإجمالي</th><th>الحالة</th>
                </tr>
            </thead>
            <tbody>
                @foreach($contracts as $contract)
                    <tr>
                        <td>{{ $contract->code }}</td>
                        <td>{{ $contract->unit?->property?->name ?? '—' }} / {{ $contract->unit?->name ?? '—' }}</td>
                        <td>{{ $contract->start_date?->format('Y/m/d') }}</td>
                        <td>{{ ($contract->termination_date ?? $contract->end_date)?->format('Y/m/d') }}</td>
                        <td>{{ number_format((float) $contract->total_with_vat, 2) }}</td>
                        <td>{{ $contractLabels[$contract->status->value] ?? $contract->status->value }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>الدفعات ({{ $payments->count() }})</h2>
    @if($payments->isEmpty())
        <div class="empty">لا دفعات.</div>
    @else
        <table>
            <thead>
                <tr><th>الكود</th><th>التاريخ</th><th>المبلغ</th><th>الطريقة</th><th>الحالة</th></tr>
            </thead>
            <tbody>
                @foreach($payments as $payment)
                    <tr>
                        <td>{{ $payment->code }}</td>
                        <td>{{ $payment->payment_date?->format('Y/m/d') }}</td>
                        <td>{{ number_format((float) $payment->amount, 2) }}</td>
                        <td>{{ $methodLabels[$payment->method] ?? $payment->method }}</td>
                        <td>{{ $paymentLabels[$payment->status->value] ?? '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>تاريخ التعديلات على البيانات الشخصية</h2>
    @if($changes->isEmpty())
        <div class="empty">لا تعديلات مسجّلة.</div>
    @else
        <table>
            <thead><tr><th>التاريخ</th><th>بواسطة</th><th>الحقول</th></tr></thead>
            <tbody>
                @foreach($changes as $change)
                    <tr>
                        <td>{{ $change['at']?->format('Y/m/d H:i') }}</td>
                        <td>{{ $change['by'] }}</td>
                        <td>{{ ($change['event'] === 'created' ? 'أُدخلت: ' : 'عُدّلت: ') . implode(' · ', $change['changed']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>طلبات المحو وما جرى عليها</h2>
    @if($requests->isEmpty())
        <div class="empty">لا طلبات مسجّلة.</div>
    @else
        <table>
            <thead><tr><th>التاريخ</th><th>النتيجة</th><th>السبب</th></tr></thead>
            <tbody>
                @foreach($requests as $request)
                    <tr>
                        <td>{{ $request['at']?->format('Y/m/d H:i') }}</td>
                        <td>{{ $request['outcome'] }}</td>
                        <td>{{ $request['reason'] ?? '—' }}{{ $request['note'] ? ' — ' . $request['note'] : '' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <div class="footer">Rental ERP · {{ now()->format('Y') }}</div>
</body>
</html>
