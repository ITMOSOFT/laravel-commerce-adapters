<?php

namespace ItmoSoft\CommerceAdapters\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use ItmoSoft\Checkout\Models\CheckoutSession;
use ItmoSoft\CommerceAdapters\DTOs\CheckoutPaymentResult;
use ItmoSoft\Payments\Contracts\PaymentGateway;
use ItmoSoft\Payments\Models\Payment;
use ItmoSoft\Payments\Exceptions\InvalidPaymentState;
use ItmoSoft\Payments\Services\PaymentManager;
use RuntimeException;

/**
 * Coordinates one full-value authorization/capture attempt for a checkout.
 * Provider calls are deliberately made outside database transactions.
 */
class CheckoutPaymentOrchestrator
{
    public function __construct(
        protected CheckoutOrderAdapter $orders,
        protected PaymentManager $payments,
    ) {
    }

    /**
     * Authorize the checkout total, then atomically create its order and local payment ledger.
     * The checkout is completed only when the order and authorized payment are persisted.
     * A successful authorization does not capture funds or advance the order to processing.
     *
     * @param array<string, mixed> $gatewayPayload Provider-specific fields; canonical values override it.
     */
    public function authorize(
        CheckoutSession $session,
        PaymentGateway $gateway,
        string $gatewayName,
        array $gatewayPayload = [],
    ): CheckoutPaymentResult {
        $this->validateGatewayName($gatewayName);
        [$amount, $currency] = $this->checkoutAmount($session);
        $attempt = $this->attempt($session);

        if (($attempt['status'] ?? null) === 'authorized' && ! empty($attempt['payment_id'])) {
            $payment = Payment::query()->findOrFail($attempt['payment_id']);
            return new CheckoutPaymentResult('authorized', $payment, $this->linkedOrder($session), 'This checkout is already authorized.');
        }

        // If the provider already authorized but local persistence previously failed,
        // reuse the saved provider result instead of issuing a new authorization.
        if (($attempt['status'] ?? null) !== 'provider_authorized') {
            if (($attempt['status'] ?? null) === 'captured') {
                throw new RuntimeException('This checkout payment has already been captured.');
            }
            $attemptNumber = (int) ($attempt['attempt_number'] ?? 0);
            if (($attempt['status'] ?? null) === 'failed') {
                $attemptNumber++;
            }
            $key = $attempt['idempotency_key'] ?? ($this->idempotencyKey($session).'-'.$attemptNumber);
            if (($attempt['status'] ?? null) === 'failed') {
                $key = $this->idempotencyKey($session).'-'.$attemptNumber;
            }
            $this->saveAttempt($session, [
                'status' => 'initiating', 'idempotency_key' => $key, 'attempt_number' => $attemptNumber,
                'gateway' => $gatewayName, 'amount' => $amount, 'currency' => $currency,
            ]);

            $result = $gateway->authorize(array_replace($gatewayPayload, [
                'amount' => $amount,
                'currency' => $currency,
                'reference' => $key,
                'idempotency_key' => $key,
                'metadata' => ['checkout_session_id' => (string) $session->getKey()],
            ]));

            if (! $result->successful) {
                $this->saveAttempt($session, [
                    'status' => 'failed', 'idempotency_key' => $key, 'gateway' => $gatewayName,
                    'amount' => $amount, 'currency' => $currency, 'message' => $result->message,
                ]);
                return new CheckoutPaymentResult('failed', null, null, $result->message, $result->data);
            }

            if (isset($result->data['authorized_amount']) && is_numeric($result->data['authorized_amount'])
                && number_format((float) $result->data['authorized_amount'], 2, '.', '') !== $amount) {
                throw new RuntimeException('The gateway authorization amount does not match the checkout total.');
            }
            if (isset($result->data['currency'])
                && strtoupper((string) $result->data['currency']) !== $currency) {
                throw new RuntimeException('The gateway authorization currency does not match the checkout currency.');
            }

            $this->saveAttempt($session, [
                'status' => 'provider_authorized', 'idempotency_key' => $key,
                'gateway' => $gatewayName, 'amount' => $amount, 'currency' => $currency,
                'gateway_reference' => $result->gatewayReference,
                'gateway_status' => $result->status, 'gateway_data' => $result->data,
            ]);
            $attempt = $this->attempt($session);
        }

        if (($attempt['gateway'] ?? null) !== $gatewayName
            || (string) ($attempt['amount'] ?? '') !== $amount
            || strtoupper((string) ($attempt['currency'] ?? '')) !== $currency) {
            throw new RuntimeException('The existing checkout payment attempt does not match this gateway, amount, or currency.');
        }

        return DB::transaction(function () use ($session, $attempt, $amount, $currency, $gatewayName): CheckoutPaymentResult {
            $locked = $this->lockSession($session);
            $current = $this->attempt($locked);
            if (($current['status'] ?? null) === 'authorized' && ! empty($current['payment_id'])) {
                return new CheckoutPaymentResult(
                    'authorized', Payment::query()->findOrFail($current['payment_id']),
                    $this->linkedOrder($locked), 'This checkout is already authorized.'
                );
            }
            if (($current['status'] ?? null) !== 'provider_authorized') {
                throw new RuntimeException('The checkout does not have a confirmed provider authorization to persist.');
            }

            $order = $this->orders->createOrder($locked);
            $payment = $this->payments->create([
                'order_id' => $order->getKey(),
                'reference' => (string) $current['idempotency_key'],
                'gateway' => $gatewayName,
                'gateway_reference' => $current['gateway_reference'] ?? null,
                'currency' => $currency,
                'amount' => $amount,
                'metadata' => [
                    'checkout_session_id' => (string) $locked->getKey(),
                    'gateway_status' => $current['gateway_status'] ?? null,
                ],
            ]);
            $payment = $this->payments->authorize($payment, [
                'amount' => $amount,
                'gateway_reference' => $current['gateway_reference'] ?? null,
                'status' => $current['gateway_status'] ?? 'authorized',
                'payload' => $current['gateway_data'] ?? [],
            ]);

            $metadata = $this->decodeArray($locked->metadata);
            $metadata[$this->metadataKey()] = array_replace($current, [
                'status' => 'authorized', 'payment_id' => $payment->getKey(),
                'order_id' => $order->getKey(), 'authorized_at' => now()->toISOString(),
            ]);
            $locked->metadata = $metadata;
            $locked->save();

            return new CheckoutPaymentResult('authorized', $payment, $order, 'Payment authorized; capture is still required.', $current['gateway_data'] ?? []);
        });
    }

    /** Capture the full remaining authorized amount. Partial capture is intentionally unsupported in this phase. */
    public function capture(
        CheckoutSession $session,
        PaymentGateway $gateway,
        array $gatewayPayload = [],
    ): CheckoutPaymentResult {
        $attempt = $this->attempt($session);
        if (($attempt['status'] ?? null) === 'captured') {
            $payment = Payment::query()->findOrFail($attempt['payment_id']);
            return new CheckoutPaymentResult('captured', $payment, $this->linkedOrder($session), 'This checkout is already captured.');
        }
        if (($attempt['status'] ?? null) !== 'authorized' || empty($attempt['payment_id'])) {
            throw new RuntimeException('Only an authorized checkout payment can be captured.');
        }

        $payment = Payment::query()->findOrFail($attempt['payment_id']);
        if ($payment->status === 'captured') {
            $this->saveAttempt($session, ['status' => 'captured', 'captured_at' => now()->toISOString()]);
            return new CheckoutPaymentResult('captured', $payment, $this->linkedOrder($session), 'Payment was already captured.');
        }
        $amount = number_format((float) $payment->authorized_amount - (float) $payment->captured_amount, 2, '.', '');
        if ((float) $amount <= 0 || $payment->status !== 'authorized') {
            throw new RuntimeException('The payment has no remaining authorized amount to capture.');
        }
        $key = (string) $attempt['idempotency_key'].':capture';

        if (($attempt['capture_status'] ?? null) !== 'provider_captured') {
            $result = $gateway->capture(array_replace($gatewayPayload, [
                'amount' => $amount,
                'currency' => strtoupper((string) $payment->currency),
                'gateway_reference' => $payment->gateway_reference,
                'idempotency_key' => $key,
                'reference' => $key,
            ]));
            if (! $result->successful) {
                return new CheckoutPaymentResult('capture_failed', $payment, $this->linkedOrder($session), $result->message, $result->data);
            }
            $this->saveAttempt($session, [
                'capture_status' => 'provider_captured', 'capture_reference' => $result->gatewayReference,
                'capture_gateway_status' => $result->status, 'capture_gateway_data' => $result->data,
            ]);
            $attempt = $this->attempt($session);
        }

        // Local ledger update is retriable without another provider capture call.
        try {
            $payment = $this->payments->capture($payment, [
                'amount' => $amount,
                'gateway_reference' => $attempt['capture_reference'] ?? $payment->gateway_reference,
                'status' => $attempt['capture_gateway_status'] ?? 'captured',
                'payload' => $attempt['capture_gateway_data'] ?? [],
            ]);
        } catch (InvalidPaymentState $exception) {
            $payment = $payment->fresh();
            if (! $payment || $payment->status !== 'captured') {
                throw $exception;
            }
        }
        $this->saveAttempt($session, ['status' => 'captured', 'captured_at' => now()->toISOString()]);

        return new CheckoutPaymentResult('captured', $payment, $this->linkedOrder($session), 'Payment captured successfully.', $attempt['capture_gateway_data'] ?? []);
    }

    protected function checkoutAmount(CheckoutSession $session): array
    {
        if ($session->status !== 'pending') {
            throw new RuntimeException('Only pending checkout sessions can start a payment.');
        }
        $totals = $this->decodeArray($session->totals);
        $raw = $totals['grand_total'] ?? null;
        if (! is_numeric($raw) || ! is_finite((float) $raw) || (float) $raw <= 0) {
            throw new InvalidArgumentException('Checkout must have a positive, valid grand total before payment.');
        }
        $currency = strtoupper(trim((string) $session->currency));
        if ($currency === '') throw new InvalidArgumentException('Checkout currency is required.');
        return [number_format((float) $raw, 2, '.', ''), $currency];
    }

    protected function attempt(CheckoutSession $session): array
    {
        $metadata = $this->decodeArray($session->metadata);
        $attempt = $metadata[$this->metadataKey()] ?? [];
        return is_array($attempt) ? $attempt : [];
    }

    protected function saveAttempt(CheckoutSession $session, array $changes): void
    {
        DB::transaction(function () use ($session, $changes): void {
            $locked = $this->lockSession($session);
            $metadata = $this->decodeArray($locked->metadata);
            $key = $this->metadataKey();
            $existing = is_array($metadata[$key] ?? null) ? $metadata[$key] : [];
            $metadata[$key] = array_replace($existing, $changes);
            $locked->metadata = $metadata;
            $locked->save();
        });
        $session->refresh();
    }

    protected function lockSession(CheckoutSession $session): CheckoutSession
    {
        $connection = DB::getDefaultConnection();
        if ($session->getConnection()->getName() !== $connection) {
            throw new RuntimeException('Checkout payment orchestration requires the default database connection.');
        }
        $class = get_class($session);
        return $class::query()->whereKey($session->getKey())->lockForUpdate()->firstOrFail();
    }

    protected function linkedOrder(CheckoutSession $session): ?\ItmoSoft\Orders\Models\Order
    {
        $attempt = $this->attempt($session);
        if (! empty($attempt['order_id'])) {
            $class = config('itmosoft-orders.models.order', \ItmoSoft\Orders\Models\Order::class);
            return $class::query()->find($attempt['order_id']);
        }
        return null;
    }

    protected function metadataKey(): string
    {
        $key = (string) config('itmosoft-commerce-adapters.checkout_payments.metadata_key', 'itmosoft_checkout_payment');
        if ($key === '') throw new RuntimeException('Checkout payment metadata key cannot be empty.');
        return $key;
    }

    protected function idempotencyKey(CheckoutSession $session): string
    {
        return 'checkout-'.$session->getKey().'-'.hash('sha256', (string) $session->public_id);
    }

    protected function validateGatewayName(string $name): void
    {
        if (trim($name) === '') throw new InvalidArgumentException('A gateway name is required.');
    }

    protected function decodeArray(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }
}
