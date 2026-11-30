<?php

declare(strict_types=1);

namespace Tahseel\Http\Controllers\Manual;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tahseel\Enums\ManualPaymentStatus;
use Tahseel\Exceptions\ManualPaymentClosedException;
use Tahseel\Exceptions\ManualPaymentNotFoundException;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Models\ManualPayment;

/**
 * The merchant's side: see what came in, open the receipt, decide.
 *
 * Every action here is behind AuthorizeManualPanel, every write is a POST with
 * CSRF, and no request field can change an amount or reach a payment that is
 * not named in the URL.
 */
final readonly class ManualPanelController
{
    public function __construct(private ManualPayments $payments) {}

    public function index(Request $request): View
    {
        $filter = $this->filter($request);

        /** @var view-string $view */
        $view = 'tahseel::manual.index';

        return view($view, [
            'payments' => $this->query($request)->limit(200)->get(),
            'filter' => $filter,
            'search' => $this->search($request),
            'tools' => [
                'search' => (bool) config('tahseel.drivers.manual.panel.search', false),
                'export' => (bool) config('tahseel.drivers.manual.panel.export', false),
                'bulk' => (bool) config('tahseel.drivers.manual.panel.bulk_approve', false),
            ],
        ]);
    }

    /**
     * The same list as the panel, as CSV. Cells that a spreadsheet would run
     * as a formula are prefixed so a customer name cannot execute in Excel.
     */
    public function export(Request $request): StreamedResponse
    {
        $query = $this->query($request);

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['reference', 'order', 'method', 'account', 'status', 'order_amount', 'payable_amount', 'currency', 'customer', 'phone', 'receipt_number', 'matched_via', 'created_at', 'decided_at', 'decided_by'], ',', '"', '');

            $query->lazyById(500)->each(function (ManualPayment $p) use ($out): void {
                fputcsv($out, array_map(self::safeCell(...), [
                    $p->reference, $p->merchant_reference, $p->method, $p->account, $p->status->value,
                    number_format($p->amount_minor / 100, 2, '.', ''), number_format($p->payableMinor() / 100, 2, '.', ''),
                    $p->currency, $p->customer_name, $p->customer_phone, $p->receipt_number ?? $p->transfer_reference,
                    $p->matched_via, $p->created_at?->toIso8601String(), $p->decided_at?->toIso8601String(), $p->decided_by,
                ]), ',', '"', '');
            });

            fclose($out);
        }, 'manual-payments.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /**
     * Approve, in one click, every payment a forwarded transfer text matched
     * to exactly one open payment. Each is decided the normal way.
     */
    public function approveMatched(Request $request): RedirectResponse
    {
        $by = 'user:'.(string) ($request->user()?->getAuthIdentifier() ?? 'unknown');
        $approved = 0;

        ManualPayment::query()
            ->where('status', ManualPaymentStatus::AwaitingReview->value)
            ->whereNotNull('matched_at')
            ->where('expires_at', '>', now())
            ->orderBy('id')
            ->pluck('reference')
            ->each(function (string $reference) use ($by, &$approved): void {
                try {
                    if ($this->payments->approve($reference, $by, 'Approved in bulk: matched by a forwarded transfer text.')['changed']) {
                        $approved++;
                    }
                } catch (ManualPaymentClosedException) {
                    // Closed meanwhile: skip it.
                }
            });

        return back()->with('tahseel', sprintf('Approved %d matched payment%s.', $approved, $approved === 1 ? '' : 's'));
    }

    public function history(string $reference): JsonResponse
    {
        try {
            $payment = $this->payments->find($reference);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        }

        return response()->json([
            'reference' => $payment->reference,
            'events' => DB::table('tahseel_manual_events')
                ->where('payment_reference', $payment->reference)
                ->orderBy('id')
                ->get(['event', 'actor', 'detail', 'created_at']),
        ]);
    }

    /**
     * @return Builder<ManualPayment>
     */
    private function query(Request $request): Builder
    {
        $open = [ManualPaymentStatus::Pending->value, ManualPaymentStatus::AwaitingReview->value];

        $query = ManualPayment::query()->orderByDesc('created_at')->orderByDesc('id');

        $query = match ($this->filter($request)) {
            'approved' => $query->where('status', ManualPaymentStatus::Approved->value),
            'rejected' => $query->where('status', ManualPaymentStatus::Rejected->value),
            'expired' => $query->where('status', ManualPaymentStatus::Expired->value),
            'matched' => $query->where('status', ManualPaymentStatus::AwaitingReview->value)->whereNotNull('matched_at'),
            'all' => $query,
            default => $query->whereIn('status', $open),
        };

        $term = $this->search($request);

        if ($term !== '') {
            $like = '%'.addcslashes($term, '\\%_').'%';

            $query->where(static function (Builder $q) use ($like): void {
                foreach (['reference', 'merchant_reference', 'receipt_number', 'transfer_reference', 'customer_phone', 'customer_name'] as $column) {
                    $q->orWhere($column, 'like', $like);
                }
            });
        }

        return $query;
    }

    private function filter(Request $request): string
    {
        $filter = (string) $request->query('status', 'open');

        return in_array($filter, ['open', 'matched', 'approved', 'rejected', 'expired', 'all'], true) ? $filter : 'open';
    }

    private function search(Request $request): string
    {
        if (! (bool) config('tahseel.drivers.manual.panel.search', false)) {
            return '';
        }

        return mb_substr(trim((string) $request->query('q', '')), 0, 80);
    }

    private static function safeCell(mixed $value): string
    {
        $text = (string) ($value ?? '');

        return $text !== '' && str_contains("=+-@\t\r", $text[0]) ? "'".$text : $text;
    }

    public function approve(Request $request, string $reference): RedirectResponse
    {
        return $this->decide($request, $reference, true);
    }

    public function reject(Request $request, string $reference): RedirectResponse
    {
        return $this->decide($request, $reference, false);
    }

    public function proof(string $reference): StreamedResponse
    {
        try {
            $payment = $this->payments->find($reference);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        }

        $path = $payment->proof_path;

        if ($path === null || $path === '') {
            abort(404);
        }

        $disk = Storage::disk($this->payments->disk());

        if (! $disk->exists($path)) {
            abort(404);
        }

        return $disk->download($path);
    }

    private function decide(Request $request, string $reference, bool $approve): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $note = is_string($validated['note'] ?? null) ? $validated['note'] : null;
        $by = 'user:'.(string) ($request->user()?->getAuthIdentifier() ?? 'unknown');

        try {
            $result = $approve
                ? $this->payments->approve($reference, $by, $note)
                : $this->payments->reject($reference, $by, $note);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        } catch (ManualPaymentClosedException $exception) {
            return back()->withErrors(['tahseel' => $exception->getMessage()]);
        }

        return back()->with('tahseel', $result['changed']
            ? ($approve ? 'Payment approved.' : 'Payment rejected.')
            : 'That payment was already decided; nothing changed.');
    }
}
