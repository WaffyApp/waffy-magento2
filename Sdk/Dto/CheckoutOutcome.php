<?php

declare(strict_types=1);

namespace Waffy\Ecommerce\Dto;

/**
 * What one checkout() call ended with.
 *
 *   status Ready        → $result has the payment URL and the buyer credential.
 *   status OtpRequired  → Waffy texted the buyer a code. Store $progress, ask the
 *                         buyer for the code, then call checkout() again with
 *                         $progress and the code.
 *
 * Either way $progress is up to date; keep it with the order.
 */
class CheckoutOutcome
{
    public function __construct(
        public readonly CheckoutStatus $status,
        public readonly CheckoutProgress $progress,
        public readonly ?CheckoutResult $result = null,
        /** The buyer's number with all but the last three digits hidden, for "we sent a code to …". */
        public readonly ?string $phoneHint = null,
    ) {
    }

    public function isReady(): bool
    {
        return $this->status === CheckoutStatus::Ready;
    }

    public function needsOtp(): bool
    {
        return $this->status === CheckoutStatus::OtpRequired;
    }
}
