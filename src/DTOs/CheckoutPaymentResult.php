<?php

namespace ItmoSoft\CommerceAdapters\DTOs;

use ItmoSoft\Orders\Models\Order;
use ItmoSoft\Payments\Models\Payment;

final class CheckoutPaymentResult
{
    public function __construct(
        public readonly string $status,
        public readonly ?Payment $payment = null,
        public readonly ?Order $order = null,
        public readonly ?string $message = null,
        public readonly array $gatewayData = [],
    ) {
    }

    public function successful(): bool
    {
        return in_array($this->status, ['authorized', 'captured'], true);
    }
}
