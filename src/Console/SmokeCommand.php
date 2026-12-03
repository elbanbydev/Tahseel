<?php

declare(strict_types=1);

namespace Tahseel\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Tahseel\Data\Customer;
use Tahseel\Data\Money;
use Tahseel\Data\PaymentRequest;
use Tahseel\TahseelManager;
use Throwable;

/**
 * Starts one payment through a driver and prints what came back, so a merchant
 * can prove their own keys work before wiring Tahseel into a checkout.
 *
 * The amount is deliberately tiny and nothing is charged: every gateway Tahseel
 * ships only reserves a payment page or a reference number at this step.
 */
final class SmokeCommand extends Command
{
    protected $signature = 'tahseel:smoke
        {--gateway= : Driver to test, defaults to tahseel.default}
        {--amount=1.00 : Amount to ask for, in the driver currency}
        {--method= : Payment method where the driver offers several, e.g. card or wallet}';

    protected $description = 'Start one sandbox payment through a driver to prove its keys work';

    /**
     * Hosts that are obviously not production. Paymob serves test and live
     * accounts from the same host, so this only drives a warning, never a block.
     */
    private const TEST_HOST_MARKERS = ['test', 'staging', 'sandbox', 'localhost', '127.0.0.1'];

    public function handle(TahseelManager $tahseel): int
    {
        $gatewayOption = $this->option('gateway');
        $gateway = is_string($gatewayOption) && $gatewayOption !== '' ? $gatewayOption : $tahseel->getDefaultDriver();
        $config = $tahseel->configuration($gateway);
        $baseUrl = $config['base_url'] ?? '';
        $endpoint = is_string($baseUrl) ? $baseUrl : '';

        $this->line('Tahseel smoke test');
        $this->line('  gateway:  '.$gateway);
        $this->line('  endpoint: '.($endpoint !== '' ? $endpoint : '(driver default)'));

        if (DriverRequirements::knows($gateway)) {
            $missing = DriverRequirements::missing($gateway, $config);

            if ($missing !== []) {
                $this->newLine();
                $this->error(sprintf('%s is missing %s.', $gateway, implode(', ', $missing)));
                $this->line('Run php artisan tahseel:check to see every driver at once.');

                return self::FAILURE;
            }
        }

        try {
            $amountOption = $this->option('amount');
            $currency = $config['currency'] ?? 'EGP';
            $amount = Money::of(
                is_scalar($amountOption) ? (string) $amountOption : '1.00',
                is_string($currency) ? $currency : 'EGP',
            );
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->line('  amount:   '.$amount->format());

        if (! $this->looksLikeTestHost($endpoint)) {
            $this->newLine();
            $this->warn(sprintf('%s does not look like a test host. Paymob serves test and live accounts from the same host, so the keys in your .env decide which one this hits.', $endpoint !== '' ? $endpoint : 'This endpoint'));
            $this->line('Nothing is charged by this command, but it does create a real payment session on that host.');
        }

        $reference = 'SMOKE-'.now()->format('Ymd-His').'-'.Str::lower(Str::random(4));
        $method = $this->option('method');
        // Some gateways (Kashier) refuse a session with no return URL. The
        // smoke test only reserves a page, so a placeholder is enough when the
        // driver has none configured.
        $configured = $config['redirection_url'] ?? null;
        $redirect = is_string($configured) && $configured !== '' ? $configured : 'https://example.com/tahseel/smoke-return';

        $request = (new PaymentRequest(
            reference: $reference,
            amount: $amount,
            customer: new Customer(
                firstName: 'Tahseel',
                lastName: 'Smoke',
                phone: '01000000000',
                email: 'smoke@example.com',
            ),
            redirectionUrl: $redirect,
        ))->withMethod(is_string($method) && $method !== '' ? $method : null);

        $this->newLine();

        try {
            $session = $tahseel->gateway($gateway)->createPayment($request);
        } catch (Throwable $e) {
            $this->error('The gateway did not accept the payment:');
            $this->line('  '.$e->getMessage());

            if ($e->getPrevious() !== null) {
                $this->line('  caused by: '.$e->getPrevious()->getMessage());
            }

            $this->newLine();
            $this->line('Nothing was charged. The message above is the gateway\'s own answer: fix the key or the account setting it names, then run this again.');

            return self::FAILURE;
        }

        $this->info('The driver answered.');
        $this->line('  reference: '.$session->reference);
        $this->line('  session:   '.$session->intentionId);

        if ($session->orderId !== null) {
            $this->line('  order:     '.$session->orderId);
        }

        if ($session->checkoutUrl !== null) {
            $this->line('  checkout:  '.$session->checkoutUrl);
        }

        if ($session->paymentReference !== null) {
            $this->line('  payment reference: '.$session->paymentReference);
        }

        if ($session->expiresAt !== null) {
            $this->line('  expires:   '.$session->expiresAt);
        }

        $this->newLine();
        $this->line('Nothing was charged: this step only reserves a payment page or a reference number.');
        $this->line('To prove the whole loop, pay it with a test card or in the sandbox dashboard and watch for the callback at '.$this->webhookUrl($gateway).'.');

        return self::SUCCESS;
    }

    private function looksLikeTestHost(string $endpoint): bool
    {
        $host = parse_url($endpoint, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return true;
        }

        foreach (self::TEST_HOST_MARKERS as $marker) {
            if (str_contains(Str::lower($host), $marker)) {
                return true;
            }
        }

        return false;
    }

    private function webhookUrl(string $gateway): string
    {
        if (! (bool) config('tahseel.webhooks.enabled', true)) {
            return '(webhooks are disabled in tahseel.webhooks.enabled)';
        }

        try {
            return route('tahseel.webhook', ['gateway' => $gateway]);
        } catch (Throwable) {
            $path = (string) config('tahseel.webhooks.path', 'tahseel/webhooks/{gateway}');

            return '/'.ltrim(str_replace('{gateway}', $gateway, $path), '/');
        }
    }
}
