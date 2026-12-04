<?php

declare(strict_types=1);

namespace Tahseel;

use Illuminate\Support\Manager;
use Tahseel\Contracts\Gateway;
use Tahseel\Contracts\IdempotencyStore;
use Tahseel\Contracts\SupportsCapture;
use Tahseel\Contracts\SupportsRefunds;
use Tahseel\Contracts\SupportsVoids;
use Tahseel\Data\CaptureRequest;
use Tahseel\Data\OperationResult;
use Tahseel\Data\PaymentRequest;
use Tahseel\Data\PaymentSession;
use Tahseel\Data\RefundRequest;
use Tahseel\Data\VoidRequest;
use Tahseel\Data\WebhookEvent;
use Tahseel\Exceptions\UnsupportedOperationException;
use Tahseel\Gateways\Adyen\AdyenGateway;
use Tahseel\Gateways\CheckoutCom\CheckoutComGateway;
use Tahseel\Gateways\Fawry\FawryGateway;
use Tahseel\Gateways\Flutterwave\FlutterwaveGateway;
use Tahseel\Gateways\Geidea\GeideaGateway;
use Tahseel\Gateways\HyperPay\HyperPayGateway;
use Tahseel\Gateways\Kashier\KashierGateway;
use Tahseel\Gateways\Klarna\KlarnaGateway;
use Tahseel\Gateways\Manual\ManualGateway;
use Tahseel\Gateways\Manual\ManualPayments;
use Tahseel\Gateways\MercadoPago\MercadoPagoGateway;
use Tahseel\Gateways\Mollie\MollieGateway;
use Tahseel\Gateways\Moyasar\MoyasarGateway;
use Tahseel\Gateways\MyFatoorah\MyFatoorahGateway;
use Tahseel\Gateways\Paymob\PaymobGateway;
use Tahseel\Gateways\PayPal\PayPalGateway;
use Tahseel\Gateways\Paystack\PaystackGateway;
use Tahseel\Gateways\PayTabs\PayTabsGateway;
use Tahseel\Gateways\PayU\PayUGateway;
use Tahseel\Gateways\Razorpay\RazorpayGateway;
use Tahseel\Gateways\Square\SquareGateway;
use Tahseel\Gateways\Stripe\StripeGateway;
use Tahseel\Gateways\Tabby\TabbyGateway;
use Tahseel\Gateways\Tamara\TamaraGateway;
use Tahseel\Gateways\Tap\TapGateway;
use Tahseel\Gateways\Telr\TelrGateway;
use Tahseel\Gateways\Viva\VivaGateway;
use Tahseel\Gateways\Xendit\XenditGateway;

/**
 * Resolves configured gateways. Laravel's Manager gives us `extend()` so an
 * application can register its own driver without touching this package.
 */
class TahseelManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('tahseel.default', PaymobGateway::NAME);
    }

    public function gateway(?string $name = null): Gateway
    {
        return $this->driver($name);
    }

    public function createPayment(PaymentRequest $request, ?string $name = null): PaymentSession
    {
        return $this->gateway($name)->createPayment($request);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function verifyAndParseWebhook(array $payload, array $query = [], array $headers = [], ?string $name = null): WebhookEvent
    {
        return $this->gateway($name)->verifyAndParseWebhook($payload, $query, $headers);
    }

    /**
     * Refund a payment through the gateway that took it.
     */
    public function refund(RefundRequest $request, ?string $name = null): OperationResult
    {
        $gateway = $this->gateway($name);

        if (! $gateway instanceof SupportsRefunds) {
            throw UnsupportedOperationException::forGateway($gateway->name(), 'refunds');
        }

        return $gateway->refund($request);
    }

    /**
     * Capture an authorized payment through the gateway that authorized it.
     */
    public function capture(CaptureRequest $request, ?string $name = null): OperationResult
    {
        $gateway = $this->gateway($name);

        if (! $gateway instanceof SupportsCapture) {
            throw UnsupportedOperationException::forGateway($gateway->name(), 'captures');
        }

        return $gateway->capture($request);
    }

    /**
     * Void a payment through the gateway that took it.
     */
    public function void(VoidRequest $request, ?string $name = null): OperationResult
    {
        $gateway = $this->gateway($name);

        if (! $gateway instanceof SupportsVoids) {
            throw UnsupportedOperationException::forGateway($gateway->name(), 'voids');
        }

        return $gateway->void($request);
    }

    /**
     * @return array<string, mixed>
     */
    public function configuration(string $name): array
    {
        $config = $this->config->get('tahseel.drivers.'.$name, []);

        return is_array($config) ? $config : [];
    }

    protected function createPaymobDriver(): Gateway
    {
        return new PaymobGateway($this->configuration(PaymobGateway::NAME), $this->idempotencyStore());
    }

    protected function createFawryDriver(): Gateway
    {
        return new FawryGateway($this->configuration(FawryGateway::NAME), $this->idempotencyStore());
    }

    protected function createKashierDriver(): Gateway
    {
        return new KashierGateway($this->configuration(KashierGateway::NAME), $this->idempotencyStore());
    }

    protected function createFlutterwaveDriver(): Gateway
    {
        return new FlutterwaveGateway($this->configuration(FlutterwaveGateway::NAME), $this->idempotencyStore());
    }

    protected function createGeideaDriver(): Gateway
    {
        return new GeideaGateway($this->configuration(GeideaGateway::NAME), $this->idempotencyStore());
    }

    protected function createMyfatoorahDriver(): Gateway
    {
        return new MyFatoorahGateway($this->configuration(MyFatoorahGateway::NAME), $this->idempotencyStore());
    }

    protected function createTapDriver(): Gateway
    {
        return new TapGateway($this->configuration(TapGateway::NAME), $this->idempotencyStore());
    }

    protected function createHyperpayDriver(): Gateway
    {
        return new HyperPayGateway($this->configuration(HyperPayGateway::NAME), $this->idempotencyStore());
    }

    protected function createCheckoutcomDriver(): Gateway
    {
        return new CheckoutComGateway($this->configuration(CheckoutComGateway::NAME), $this->idempotencyStore());
    }

    protected function createPaypalDriver(): Gateway
    {
        return new PayPalGateway($this->configuration(PayPalGateway::NAME), $this->idempotencyStore());
    }

    protected function createStripeDriver(): Gateway
    {
        return new StripeGateway($this->configuration(StripeGateway::NAME), $this->idempotencyStore());
    }

    protected function createPaystackDriver(): Gateway
    {
        return new PaystackGateway($this->configuration(PaystackGateway::NAME), $this->idempotencyStore());
    }

    protected function createMoyasarDriver(): Gateway
    {
        return new MoyasarGateway($this->configuration(MoyasarGateway::NAME), $this->idempotencyStore());
    }

    protected function createRazorpayDriver(): Gateway
    {
        return new RazorpayGateway($this->configuration(RazorpayGateway::NAME), $this->idempotencyStore());
    }

    protected function createMercadopagoDriver(): Gateway
    {
        return new MercadoPagoGateway($this->configuration(MercadoPagoGateway::NAME), $this->idempotencyStore());
    }

    protected function createMollieDriver(): Gateway
    {
        return new MollieGateway($this->configuration(MollieGateway::NAME), $this->idempotencyStore());
    }

    protected function createAdyenDriver(): Gateway
    {
        return new AdyenGateway($this->configuration(AdyenGateway::NAME), $this->idempotencyStore());
    }

    protected function createTamaraDriver(): Gateway
    {
        return new TamaraGateway($this->configuration(TamaraGateway::NAME), $this->idempotencyStore());
    }

    protected function createTabbyDriver(): Gateway
    {
        return new TabbyGateway($this->configuration(TabbyGateway::NAME), $this->idempotencyStore());
    }

    protected function createPayuDriver(): Gateway
    {
        return new PayUGateway($this->configuration(PayUGateway::NAME), $this->idempotencyStore());
    }

    protected function createVivaDriver(): Gateway
    {
        return new VivaGateway($this->configuration(VivaGateway::NAME), $this->idempotencyStore());
    }

    protected function createTelrDriver(): Gateway
    {
        return new TelrGateway($this->configuration(TelrGateway::NAME), $this->idempotencyStore());
    }

    protected function createXenditDriver(): Gateway
    {
        return new XenditGateway($this->configuration(XenditGateway::NAME), $this->idempotencyStore());
    }

    protected function createSquareDriver(): Gateway
    {
        return new SquareGateway($this->configuration(SquareGateway::NAME), $this->idempotencyStore());
    }

    protected function createKlarnaDriver(): Gateway
    {
        return new KlarnaGateway($this->configuration(KlarnaGateway::NAME), $this->idempotencyStore());
    }

    protected function createPaytabsDriver(): Gateway
    {
        return new PayTabsGateway($this->configuration(PayTabsGateway::NAME), $this->idempotencyStore());
    }

    protected function createManualDriver(): Gateway
    {
        return new ManualGateway($this->container->make(ManualPayments::class));
    }

    private function idempotencyStore(): IdempotencyStore
    {
        return $this->container->make(IdempotencyStore::class);
    }
}
