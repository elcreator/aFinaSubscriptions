<?php

namespace Elcreator\aFinaSubscriptions\Refunds;

/**
 * What a refund action did: the refund of the period ($status is `covered` when earlier refunds, e.g. one made in the
 * provider's dashboard, already returned the amount and nothing was sent), whether access ended, and how the provider
 * answered the cancel (`confirmed`, `pending`, `unknown`, `rejected`, `error`, or `not_needed` when it no longer bills or
 * another refund of the subscription already has a confirmed or open cancel).
 */
final readonly class RefundReceipt
{
    public function __construct(
        public string $kind,
        public string $subscriptionId,
        public string $periodId,
        public string $status,
        public int $amountMinor,
        public string $currency,
        public ?string $refundId,
        public bool $revoked,
        public string $providerCancel,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'subscription_id' => $this->subscriptionId,
            'period_id' => $this->periodId,
            'refund_status' => $this->status,
            'amount_minor' => $this->amountMinor,
            'currency' => $this->currency,
            'refund_id' => $this->refundId,
            'access_ended' => $this->revoked,
            'provider_cancel' => $this->providerCancel,
        ];
    }
}
