<!DOCTYPE html>
@php
    $t = static fn (string $key, array $replace = []): string => trans('tahseel::panel.'.$key, $replace, $locale);
@endphp
<html lang="{{ $locale }}" dir="{{ $t('dir') }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $t('title') }}</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 2rem; color: #111; }
        table { border-collapse: collapse; width: 100%; font-size: 0.9rem; }
        th, td { text-align: start; padding: 0.5rem; border-bottom: 1px solid #ddd; vertical-align: top; }
        th { background: #f6f6f6; }
        .status { font-weight: 600; }
        .muted { color: #666; }
        form { display: inline; }
        input[type=text] { padding: 0.25rem; width: 12rem; }
        button { padding: 0.25rem 0.6rem; cursor: pointer; }
        nav a { margin-inline-end: 0.75rem; }
        .alert { padding: 0.5rem 0.75rem; background: #e8f5e9; border: 1px solid #b7dfba; margin-bottom: 1rem; }
        .errors { padding: 0.5rem 0.75rem; background: #fdecea; border: 1px solid #f5c2bd; margin-bottom: 1rem; }
    </style>
</head>
<body>
<h1>{{ $t('title') }}</h1>

<nav>
    <a href="?status=open">{{ $t('nav.open') }}</a>
    <a href="?status=approved">{{ $t('nav.approved') }}</a>
    <a href="?status=rejected">{{ $t('nav.rejected') }}</a>
    <a href="?status=expired">{{ $t('nav.expired') }}</a>
    <a href="?status=all">{{ $t('nav.all') }}</a>
</nav>

@if ($tools['search'] || $tools['export'])
<form method="GET" style="margin: 0.75rem 0;">
    <input type="hidden" name="status" value="{{ $filter }}">
    @if ($tools['search'])
        <input type="text" name="q" value="{{ $search }}" maxlength="80" placeholder="{{ $t('search_placeholder') }}">
        <button type="submit">{{ $t('search_button') }}</button>
    @endif
    @if ($tools['export'])
        <a href="{{ route('tahseel.manual.panel.export', ['status' => $filter, 'q' => $search]) }}">{{ $t('export_csv') }}</a>
    @endif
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
    <p class="muted">{{ $t('empty') }}</p>
@else
    <table>
        <thead>
        <tr>
            <th>{{ $t('table.reference') }}</th>
            <th>{{ $t('table.amount') }}</th>
            <th>{{ $t('table.method') }}</th>
            <th>{{ $t('table.customer') }}</th>
            <th>{{ $t('table.order') }}</th>
            <th>{{ $t('table.status') }}</th>
            <th>{{ $t('table.transfer') }}</th>
            <th>{{ $t('table.decide') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($payments as $payment)
            <tr>
                <td>{{ $payment->reference }}</td>
                <td>{{ $payment->amountLabel() }}</td>
                <td>{{ $payment->method_label }}<br><span class="muted">{{ $payment->account }}</span></td>
                <td>
                    {{ $payment->customer_name }}
                    @if ($payment->customer_phone)
                        <br><span class="muted">{{ $payment->customer_phone }}</span>
                    @endif
                </td>
                <td>{{ $payment->merchant_reference }}</td>
                <td class="status">
                    {{ $t('status.'.$payment->status->value) }}
                    @if ($payment->status->isOpen() && $payment->hasExpired())
                        <br><span class="muted">{{ $t('expired_since', ['time' => $payment->expires_at?->diffForHumans()]) }}</span>
                    @endif
                </td>
                <td>
                    {{ $payment->transfer_reference ?? '—' }}
                    @if ($payment->proof_path)
                        <br><a href="{{ route('tahseel.manual.panel.proof', ['reference' => $payment->reference]) }}">{{ $t('receipt') }}</a>
                    @endif
                </td>
                <td>
                    @if ($payment->status->value === 'awaiting_review' || ($payment->status->isOpen() && ! $payment->hasExpired()))
                        {{-- A payment with a receipt in hand can be decided however late; one nobody answered cannot, once its window closed. --}}
                        <form method="POST" action="{{ route('tahseel.manual.panel.approve', ['reference' => $payment->reference]) }}">
                            @csrf
                            <input type="text" name="note" maxlength="500" placeholder="{{ $t('note_optional') }}">
                            <button type="submit">{{ $t('approve') }}</button>
                        </form>
                        <form method="POST" action="{{ route('tahseel.manual.panel.reject', ['reference' => $payment->reference]) }}">
                            @csrf
                            <button type="submit">{{ $t('reject') }}</button>
                        </form>
                    @else
                        <span class="muted">{{ $payment->decided_at?->toDayDateTimeString() ?? '—' }}</span>
                        @if ($payment->status->value !== 'approved')
                            {{-- Approved is final: the money was confirmed. Rejected or expired can go back to a human. --}}
                            <form method="POST" action="{{ route('tahseel.manual.panel.reopen', ['reference' => $payment->reference]) }}">
                                @csrf
                                <input type="text" name="note" maxlength="500" placeholder="{{ $t('reopen_why') }}">
                                <button type="submit">{{ $t('reopen') }}</button>
                            </form>
                        @endif
                    @endif
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>

    @if ($payments->hasPages())
        <nav style="margin-top: 1rem;">
            @if (! $payments->onFirstPage())
                <a href="{{ $payments->previousPageUrl() }}">&larr; {{ $t('previous') }}</a>
            @endif
            <span class="muted">{{ $t('page', ['page' => $payments->currentPage()]) }}</span>
            @if ($payments->hasMorePages())
                <a href="{{ $payments->nextPageUrl() }}">{{ $t('next') }} &rarr;</a>
            @endif
        </nav>
    @endif
@endif
</body>
</html>
