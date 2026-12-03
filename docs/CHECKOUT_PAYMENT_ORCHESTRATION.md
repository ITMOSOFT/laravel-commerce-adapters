# Checkout ↔ Payments orchestration (Workstream 06)

This patch adds `CheckoutPaymentOrchestrator` to `laravel-commerce-adapters`.
It uses the existing `CheckoutOrderAdapter`, `PaymentGateway` contract, and
`PaymentManager`; it does not create tables or write to another package's tables.

## Lifecycle

1. The caller selects/resolves a configured `PaymentGateway` implementation and passes it to `authorize()`.
2. The orchestrator validates the pending checkout's server-calculated `totals.grand_total` and currency.
3. It persists an idempotency key and `initiating` attempt state, commits that transaction, then calls the provider.
4. A decline records `failed` and leaves the checkout pending/retryable. A provider timeout leaves `initiating`; retry uses the same key.
5. A successful provider authorization is persisted as `provider_authorized` before local order creation. Retrying after a local failure resumes from this state without authorizing again.
6. In one local database transaction, the existing order adapter creates the order/completes checkout, then `PaymentManager` creates and authorizes the payment ledger. The order remains pending; authorization alone does not trigger order processing.
7. `capture()` captures the full remaining authorized amount at the provider, then records the capture with `PaymentManager`. The existing `PaymentOrderAdapter` listener advances the order only when aggregate captured payments cover its total.

## Usage

Resolve the desired driver using the application's existing payment-driver setup, then pass the `PaymentGateway` instance. The adapter intentionally does not assume a registry method name because the gateway registry belongs to the separately versioned `laravel-payments` package.

```php
use ItmoSoft\CommerceAdapters\Services\CheckoutPaymentOrchestrator;
use ItmoSoft\Payments\Contracts\PaymentGateway;

$orchestrator = app(CheckoutPaymentOrchestrator::class);
$gateway = app(PaymentGateway::class); // bind this to the selected configured driver

$authorized = $orchestrator->authorize(
    $checkoutSession,
    $gateway,
    'stripe',
    ['payment_method' => $paymentMethodId],
);

if ($authorized->status === 'authorized') {
    // Capture now or later after any required business checks.
    $captured = $orchestrator->capture($checkoutSession, $gateway);
}
```

`PaymentGateway` implementations must honor the supplied `idempotency_key` for
provider-side create/authorize and capture requests. Provider-specific fields may
be passed in `gatewayPayload`; canonical amount, currency, reference and
idempotency values are applied by the orchestrator.

## Scope and limitations in this phase

- Full-value authorization and full remaining capture only. Partial capture,
  multiple capture, void/cancel races, asynchronous webhook normalization and
  automated reconciliation are not exposed by this orchestrator yet.
- A provider authorization is a real external side effect. The persisted
  `provider_authorized` state allows local order/ledger creation to be retried,
  but operators must still reconcile provider-side authorizations if a checkout
  is abandoned after authorization.
- The participating packages must share the application's default database
  connection for the local order, checkout, and payment-ledger transaction.
- Existing `laravel-payments` storage currently uses two-decimal amounts and
  float-based lifecycle arithmetic. This patch preserves that package contract;
  it does not claim support for zero- or three-decimal currencies. The caller
  should restrict supported currencies to those compatible with the existing
  ledger until its money migration workstream is completed.
- The checkout is marked completed when an order and authorized payment ledger
  are committed. The order remains pending until a successful capture is
  recorded and the existing payment/order adapter reconciles it.

## Configuration

`itmosoft-commerce-adapters.checkout_payments.metadata_key` stores the
orchestration state in the checkout session's own metadata JSON. No migration
is required.
