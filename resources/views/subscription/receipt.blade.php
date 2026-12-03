<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Subscription Payment Receipt</title>
    <style>
        body { font-family: sans-serif; font-size: 12px; color: #17324D; }
        h1 { font-size: 18px; color: #17324D; margin-bottom: 2px; }
        p.meta { color: #64748B; margin-top: 0; margin-bottom: 20px; }
        table { width: 100%; border-collapse: collapse; margin-top: 12px; }
        td { padding: 6px 8px; }
        td.label { color: #64748B; width: 40%; }
        td.value { font-weight: bold; }
        .amount { font-size: 20px; color: #178B4A; margin: 16px 0; }
        .business { color: #64748B; font-size: 10px; margin-top: 24px; border-top: 1px solid #E2E8F0; padding-top: 8px; }
        .note { color: #64748B; font-size: 10px; margin-top: 4px; }
    </style>
</head>
<body>
    <h1>{{ config('legal.platform_name') }} — Subscription Payment Receipt</h1>
    <p class="meta">Receipt #SUB-{{ $payment->id }} · Issued {{ now()->format('d M Y, H:i') }}</p>

    <table>
        <tr><td class="label">Billed To</td><td class="value">{{ $payment->user->name }}</td></tr>
        <tr><td class="label">Plan</td><td class="value">{{ $payment->plan->name }} ({{ ucfirst($payment->plan->billing_period) }})</td></tr>
        <tr><td class="label">Subscription Period Covered</td><td class="value">{{ $payment->period_start?->format('d M Y') }} – {{ $payment->period_end?->format('d M Y') }}</td></tr>
        <tr><td class="label">Payment Date</td><td class="value">{{ $payment->verified_at?->format('d M Y') }}</td></tr>
        <tr><td class="label">Method</td><td class="value">{{ $payment->payment_method === 'mpesa_stk' ? 'M-Pesa (STK Push)' : 'M-Pesa (Manual)' }}</td></tr>
        <tr><td class="label">Reference</td><td class="value">{{ $payment->reference }}</td></tr>
        <tr><td class="label">M-Pesa Code</td><td class="value">{{ $payment->mpesa_receipt ?? '—' }}</td></tr>
    </table>

    <p class="amount">Amount Paid: {{ $payment->currency }} {{ number_format($payment->amount, 2) }}</p>

    <div class="business">
        <p>{{ config('legal.business_name') }} · {{ config('legal.legal_structure') }} · Reg. No. {{ config('legal.registration_number') }}</p>
        <p>{{ config('legal.business_address') }}</p>
        <p class="note">This is a receipt for a subscription payment, not a tax invoice.</p>
    </div>
</body>
</html>
