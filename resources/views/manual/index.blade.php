<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Manual payments</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #111; }
        table { border-collapse: collapse; width: 100%; font-size: 0.9rem; }
        th, td { text-align: left; padding: 0.5rem; border-bottom: 1px solid #ddd; vertical-align: top; }
        th { background: #f6f6f6; }
        .status { font-weight: 600; }
        .muted { color: #666; }
        form { display: inline; }
        input[type=text] { padding: 0.25rem; width: 12rem; }
        button { padding: 0.25rem 0.6rem; cursor: pointer; }
        nav a { margin-right: 0.75rem; }
        .alert { padding: 0.5rem 0.75rem; background: #e8f5e9; border: 1px solid #b7dfba; margin-bottom: 1rem; }
        .errors { padding: 0.5rem 0.75rem; background: #fdecea; border: 1px solid #f5c2bd; margin-bottom: 1rem; }
    </style>
</head>
<body>
<h1>Manual payments</h1>

<nav>
    <a href="?status=open">Open</a>
    <a href="?status=approved">Approved</a>
    <a href="?status=matched">Matched by SMS</a>
    <a href="?status=rejected">Rejected</a>
    <a href="?status=expired">Expired</a>
    <a href="?status=all">All</a>
</nav>

@if ($tools['search'] || $tools['export'])
<form method="GET" style="margin: 0.75rem 0;">
    <input type="hidden" name="status" value="{{ $filter }}">
    @if ($tools['search'])
        <input type="text" name="q" value="{{ $search }}" maxlength="80" placeholder="reference, order, receipt, phone, name">
        <button type="submit">Search</button>
    @endif
    @if ($tools['export'])
        <a href="{{ route('tahseel.manual.panel.export', ['status' => $filter, 'q' => $search]) }}">Export CSV</a>
    @endif
</form>
@endif

@if ($tools['bulk'] && $filter === 'matched' && $payments->isNotEmpty())
    <form method="POST" action="{{ route('tahseel.manual.panel.approve-matched') }}" onsubmit="return confirm('Approve every payment shown here? Each was matched by a forwarded text, which can be forged.');">
        @csrf
        <button type="submit">Approve all matched</button>
    </form>
@endif

@if (session('tahseel'))
    <p class="alert">{{ session('tahseel') }}</p>
@endif

@if ($errors->any())
    <div class="errors">
        @foreach ($errors->all() as $error)
            <p>{{ $error }}</p>
        @endforeach
    </div>
@endif

@if ($payments->isEmpty())
    <p class="muted">Nothing here.</p>
@else
    <table>
        <thead>
        <tr>
            <th>Reference</th>
            <th>Amount</th>
            <th>Method</th>
            <th>Customer</th>
            <th>Order</th>
            <th>Status</th>
            <th>Transfer</th>
            <th>Decide</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($payments as $payment)
            <tr>
                <td>{{ $payment->reference }}</td>
                <td>{{ $payment->payableLabel() }}@if ($payment->payableMinor() !== $payment->amount_minor) <small>(order {{ $payment->amountLabel() }})</small>@endif @if ($payment->matched_via) <small>matched by {{ $payment->matched_via }}</small>@endif</td>
                <td>{{ $payment->method_label }}<br><span class="muted">{{ $payment->account }}</span></td>
                <td>
                    {{ $payment->customer_name }}
                    @if ($payment->customer_phone)
                        <br><span class="muted">{{ $payment->customer_phone }}</span>
                    @endif
                </td>
                <td>{{ $payment->merchant_reference }}</td>
                <td class="status">
                    {{ $payment->status->value }}
                    @if ($payment->status->isOpen() && $payment->hasExpired())
                        <br><span class="muted">expired {{ $payment->expires_at?->diffForHumans() }}</span>
                    @endif
                </td>
                <td>
                    {{ $payment->transfer_reference ?? '—' }}
                    @if ($payment->proof_path)
                        <br><a href="{{ route('tahseel.manual.panel.proof', ['reference' => $payment->reference]) }}">receipt</a>
                    @endif
                </td>
                <td>
                    @if ($payment->status->isOpen() && ! $payment->hasExpired())
                        <form method="POST" action="{{ route('tahseel.manual.panel.approve', ['reference' => $payment->reference]) }}">
                            @csrf
                            <input type="text" name="note" maxlength="500" placeholder="note (optional)">
                            <button type="submit">Approve</button>
                        </form>
                        <form method="POST" action="{{ route('tahseel.manual.panel.reject', ['reference' => $payment->reference]) }}">
                            @csrf
                            <button type="submit">Reject</button>
                        </form>
                    @else
                        <span class="muted">{{ $payment->decided_at?->toDayDateTimeString() ?? '—' }}</span>
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endif
</body>
</html>
