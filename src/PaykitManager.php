<?php

declare(strict_types=1);

namespace Paykit;

use Illuminate\Support\Manager;
use Paykit\Contracts\Gateway;
use Paykit\Contracts\IdempotencyStore;
use Paykit\Contracts\SupportsCapture;
use Paykit\Contracts\SupportsRefunds;
use Paykit\Contracts\SupportsVoids;
use Paykit\Data\CaptureRequest;
use Paykit\Data\OperationResult;
use Paykit\Data\PaymentRequest;
use Paykit\Data\PaymentSession;
use Paykit\Data\RefundRequest;
use Paykit\Data\VoidRequest;
use Paykit\Data\WebhookEvent;
use Paykit\Exceptions\UnsupportedOperationException;
use Paykit\Gateways\Adyen\AdyenGateway;
use Paykit\Gateways\CheckoutCom\CheckoutComGateway;
use Paykit\Gateways\Fawry\FawryGateway;
use Paykit\Gateways\Flutterwave\FlutterwaveGateway;
use Paykit\Gateways\Geidea\GeideaGateway;
use Paykit\Gateways\HyperPay\HyperPayGateway;
use Paykit\Gateways\Kashier\KashierGateway;
use Paykit\Gateways\Klarna\KlarnaGateway;
use Paykit\Gateways\Manual\ManualGateway;
use Paykit\Gateways\Manual\ManualPayments;
use Paykit\Gateways\MercadoPago\MercadoPagoGateway;
use Paykit\Gateways\Mollie\MollieGateway;
use Paykit\Gateways\Moyasar\MoyasarGateway;
use Paykit\Gateways\MyFatoorah\MyFatoorahGateway;
use Paykit\Gateways\Paymob\PaymobGateway;
use Paykit\Gateways\PayPal\PayPalGateway;
use Paykit\Gateways\Paystack\PaystackGateway;
use Paykit\Gateways\PayTabs\PayTabsGateway;
use Paykit\Gateways\PayU\PayUGateway;
use Paykit\Gateways\Razorpay\RazorpayGateway;
use Paykit\Gateways\Square\SquareGateway;
use Paykit\Gateways\Stripe\StripeGateway;
use Paykit\Gateways\Tabby\TabbyGateway;
use Paykit\Gateways\Tamara\TamaraGateway;
use Paykit\Gateways\Tap\TapGateway;
use Paykit\Gateways\Telr\TelrGateway;
use Paykit\Gateways\Viva\VivaGateway;
use Paykit\Gateways\Xendit\XenditGateway;

/**
 * Resolves configured gateways. Laravel's Manager gives us `extend()` so an
 * application can register its own driver without touching this package.
 */
class PaykitManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('paykit.default', PaymobGateway::NAME);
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
        $config = $this->config->get('paykit.drivers.'.$name, []);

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
