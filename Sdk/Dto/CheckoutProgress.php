<?php

declare(strict_types=1);

namespace Waffy\Ecommerce\Dto;

use Waffy\Ecommerce\Model\CustomerConsent;

/**
 * How far a checkout got. checkout() and prepareContract() fill it in after
 * every step that succeeds, so when one fails the caller still has everything
 * before it: pass it back and only the failed step and the ones after it run
 * again. The contract that was already created is reused, never replaced.
 *
 * It is plain data. Store it with the order between HTTP requests:
 *
 *     $order->save('waffy_progress', $progress->toArray());
 *     $progress = CheckoutProgress::fromArray($order->get('waffy_progress'));
 *
 * Store it encrypted on a legacy organization: it can hold the buyer's token.
 *
 * The milestone id (contract->milestoneId) is the key Waffy's webhooks arrive
 * under, and it is here as soon as Create milestone succeeds.
 */
class CheckoutProgress
{
    public function __construct(
        /** Set once Create contract succeeded. */
        public ?string $contractId = null,
        /** Set once Create milestone succeeded (contract + milestone + shortId). */
        public ?PreparedContract $contract = null,
        /** True once Add parties succeeded. */
        public bool $partiesAdded = false,
        /** The payment page URL, once Get payment URL succeeded. */
        public ?string $paymentUrl = null,
        /** True once the buyer is linked to the organization (Waffy ID). */
        public bool $customerLinked = false,
        /** Whether the organization must collect the buyer's consent (Waffy ID). */
        public bool $consentRequired = false,
        /** True once an OTP was sent for this checkout. */
        public bool $otpSent = false,
        /** True once the buyer's consent is settled: verified, or not required. */
        public bool $consentDone = false,
        public ?CustomerConsent $consent = null,
        /** The buyer's token (legacy organizations only). */
        public ?string $customerToken = null,
    ) {
    }

    /** True once contract, milestone and parties are all done. */
    public function contractPrepared(): bool
    {
        return $this->contract !== null && $this->partiesAdded;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'contractId' => $this->contractId,
            'contract'   => $this->contract === null ? null : [
                'contractId'  => $this->contract->contractId,
                'milestoneId' => $this->contract->milestoneId,
                'shortId'     => $this->contract->shortId,
            ],
            'partiesAdded'    => $this->partiesAdded,
            'paymentUrl'      => $this->paymentUrl,
            'customerLinked'  => $this->customerLinked,
            'consentRequired' => $this->consentRequired,
            'otpSent'         => $this->otpSent,
            'consentDone'     => $this->consentDone,
            'consent'         => $this->consent === null ? null : [
                'status'     => $this->consent->status,
                'type'       => $this->consent->type,
                'required'   => $this->consent->required,
                'autoAccept' => $this->consent->autoAccept,
                'linkSent'   => $this->consent->linkSent,
            ],
            'customerToken' => $this->customerToken,
        ];
    }

    /** @param array<string, mixed>|null $data What toArray() returned; null or [] for a fresh start. */
    public static function fromArray(?array $data): self
    {
        $data ??= [];
        $string = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        $contract = null;
        if (is_array($data['contract'] ?? null)
            && is_string($data['contract']['contractId'] ?? null)
            && is_string($data['contract']['milestoneId'] ?? null)) {
            $contract = new PreparedContract(
                contractId: $data['contract']['contractId'],
                milestoneId: $data['contract']['milestoneId'],
                shortId: $string($data['contract']['shortId'] ?? null),
            );
        }

        $consent = null;
        if (is_array($data['consent'] ?? null)) {
            $consent = new CustomerConsent(
                status: $string($data['consent']['status'] ?? null),
                type: $string($data['consent']['type'] ?? null),
                required: (bool) ($data['consent']['required'] ?? false),
                autoAccept: (bool) ($data['consent']['autoAccept'] ?? false),
                linkSent: (bool) ($data['consent']['linkSent'] ?? false),
            );
        }

        return new self(
            contractId: $string($data['contractId'] ?? null) ?? $contract?->contractId,
            contract: $contract,
            partiesAdded: (bool) ($data['partiesAdded'] ?? false),
            paymentUrl: $string($data['paymentUrl'] ?? null),
            customerLinked: (bool) ($data['customerLinked'] ?? false),
            consentRequired: (bool) ($data['consentRequired'] ?? false),
            otpSent: (bool) ($data['otpSent'] ?? false),
            consentDone: (bool) ($data['consentDone'] ?? false),
            consent: $consent,
            customerToken: $string($data['customerToken'] ?? null),
        );
    }
}
