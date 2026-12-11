<?php

namespace Elcreator\aFinaSubscriptions\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Finance\Events\RefundRequestEvents;
use Elcreator\aFinaSubscriptions\Refunds\PeriodNotRecordedYet;
use Elcreator\aFinaSubscriptions\Refunds\RefundEvents;
use Elcreator\aFinaSubscriptions\Refunds\RefundNotLinkedYet;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * aFina consumer of one environment for refunds of subscription periods: PaymentRefunded (credits to take back)
 * and RefundRequestDecided (the buyer's mail, an approved withdrawal). Only events of aFina Finance are taken.
 */
final class RefundEventsSubscriber implements EventSubscriberInterface
{
    public const VERSION = 'v1';
    public const TYPES = [PaymentContract::REFUNDED, RefundRequestEvents::DECIDED];
    public const AWAITING_PERIOD = 'AWAITING_SUBSCRIPTION_PERIOD';

    /** Ids, amounts and codes only: no customer data. */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/refund_id', '/payment_id', '/amount_minor', '/currency', '/environment', '/invoice_ref', '/refunded_at', '/request_id',
            '/decision', '/reason', '/reason_code', '/source', '/decided_by', '/refund_status', '/bank_days'],
        'mask' => [],
    ];

    private const NEEDS = [
        PaymentContract::REFUNDED => ['refund_id', 'payment_id', 'amount_minor', 'currency', 'environment'],
        RefundRequestEvents::DECIDED => ['request_id', 'payment_id', 'decision', 'amount_minor', 'currency', 'reason_code', 'source', 'environment'],
    ];

    /** @param \Closure(): RefundEvents $events built on first delivery */
    public function __construct(private string $environment, private \Closure $events)
    {
    }

    public function id(): string
    {
        return KernelEventsSubscriber::SOURCE . '/' . $this->environment . '/refunds.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return self::TYPES;
    }

    /** Subscribes for the environment and installs its policy unless the owner configured one. */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = self::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, '', $this->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        if (!in_array($event->event_type, self::TYPES, true) || $event->source !== KernelEventsSubscriber::KERNEL_SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        $needs = self::NEEDS[$event->event_type];

        // An approved decision without them would mail the approval but skip the withdrawal's revoke and cancel.
        if ($event->event_type === RefundRequestEvents::DECIDED && ($event->payload['decision'] ?? null) === 'approved') {
            $needs = [...$needs, 'refund_id', 'refund_status'];
        }

        foreach ($needs as $member) {
            if (!array_key_exists($member, $event->payload)) {
                throw new PermanentIntegrationException("MINIMISATION_POLICY_MISSING: {$event->event_type} lacks {$member}.",
                    'aFinaSubscriptions::global.remedy_minimisation_refunds');
            }
        }

        if ($event->payload['environment'] !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        try {
            $events = ($this->events)();

            return DeliveryOutcome::succeeded($event->event_type === PaymentContract::REFUNDED ? $events->refunded($event) : $events->decided($event));
        } catch (RefundNotLinkedYet $e) {
            return DeliveryOutcome::retry($e->getMessage(), 60);
        } catch (PeriodNotRecordedYet $e) {
            return DeliveryOutcome::park(self::AWAITING_PERIOD, $e->getMessage(), []);
        }
    }
}
