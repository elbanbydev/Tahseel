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
            'payments' => $this->query($request)->simplePaginate(50)->appends(['status' => $filter, 'q' => $this->search($request)]),
            'filter' => $filter,
            'search' => $this->search($request),
            'locale' => $this->locale(),
            'tools' => [
                'search' => (bool) config('tahseel.drivers.manual.panel.search', false),
                'export' => (bool) config('tahseel.drivers.manual.panel.export', false),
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

            fputcsv($out, ['reference', 'order', 'method', 'account', 'status', 'amount', 'currency', 'customer', 'phone', 'transfer_reference', 'created_at', 'decided_at', 'decided_by'], ',', '"', '');

            $query->lazyById(500)->each(function (ManualPayment $p) use ($out): void {
                fputcsv($out, array_map(self::safeCell(...), [
                    $p->reference, $p->merchant_reference, $p->method, $p->account, $p->status->value,
                    number_format($p->amount_minor / 100, 2, '.', ''),
                    $p->currency, $p->customer_name, $p->customer_phone, $p->transfer_reference,
                    $p->created_at?->toIso8601String(), $p->decided_at?->toIso8601String(), $p->decided_by,
                ]), ',', '"', '');
            });

            fclose($out);
        }, 'manual-payments.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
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
            'all' => $query,
            default => $query->whereIn('status', $open),
        };

        $term = $this->search($request);

        if ($term !== '') {
            // `!` is the escape character: it works the same on MySQL, PostgreSQL and SQLite.
            $like = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

            $query->where(static function (Builder $q) use ($like): void {
                foreach (['reference', 'merchant_reference', 'transfer_reference', 'customer_phone', 'customer_name'] as $column) {
                    $q->orWhereRaw($column." like ? escape '!'", [$like]);
                }
            });
        }

        return $query;
    }

    /**
     * The panel speaks the app's language unless the config names another
     * one (TAHSEEL_MANUAL_PANEL_LOCALE). An unknown locale simply falls
     * back to the package's English strings.
     */
    private function locale(): string
    {
        $locale = config('tahseel.drivers.manual.panel.locale');

        return is_string($locale) && trim($locale) !== '' ? trim($locale) : app()->getLocale();
    }

    private function filter(Request $request): string
    {
        $filter = (string) $request->query('status', 'open');

        return in_array($filter, ['open', 'approved', 'rejected', 'expired', 'all'], true) ? $filter : 'open';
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

    public function reopen(Request $request, string $reference): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $note = is_string($validated['note'] ?? null) ? $validated['note'] : null;
        $by = 'user:'.(string) ($request->user()?->getAuthIdentifier() ?? 'unknown');

        try {
            $result = $this->payments->reopen($reference, $by, $note);
        } catch (ManualPaymentNotFoundException) {
            abort(404);
        } catch (ManualPaymentClosedException $exception) {
            return back()->withErrors(['tahseel' => $exception->getMessage()]);
        }

        return back()->with('tahseel', $result['changed']
            ? trans('tahseel::panel.flash.reopened', [], $this->locale())
            : trans('tahseel::panel.flash.nothing_changed', [], $this->locale()));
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
            ? trans('tahseel::panel.flash.'.($approve ? 'approved' : 'rejected'), [], $this->locale())
            : trans('tahseel::panel.flash.already_decided', [], $this->locale()));
    }
}
