<?php

namespace Elcreator\aFinaSubscriptions\Delivery;

use Elcreator\aFina\Delivery\DeliveryOutcome;
use Elcreator\aFina\Delivery\EventSubscriberInterface;
use Elcreator\aFina\Delivery\PermanentIntegrationException;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFinaSubscriptions\Plans\InvalidPlanConfig;
use Elcreator\aFinaSubscriptions\Subscriptions\StateApplier;
use Illuminate\Contracts\Config\Repository as Config;

/**
 * aFina consumer of one environment for the three subscription events of the kernel. They share the subscription's
 * aggregate, so one consumer receives them in order; StateApplier still applies by revision and invoice, so a repeat
 * or a redelivery changes nothing. Only events of aFina Finance (`source` afina) are taken.
 */
final class KernelEventsSubscriber implements EventSubscriberInterface
{
    public const SOURCE = 'afinasubscriptions';
    public const VERSION = 'v1';
    public const KERNEL_SOURCE = 'afina';

    /** Members each type needs; missing ones mean the minimisation policy hides them. */
    private const NEEDS = [
        SubscriptionContract::CHANGED => ['subscription_id', 'environment', 'status', 'price_ref', 'cancel_at_period_end', 'revision', 'observed_at'],
        SubscriptionContract::INVOICE_PAID => ['invoice_id', 'subscription_id', 'environment', 'payment_id', 'amount_minor', 'currency', 'paid_at', 'billing_reason'],
        SubscriptionContract::INVOICE_FAILED => ['invoice_id', 'subscription_id', 'environment', 'failed_at'],
    ];

    /** @param \Closure(): StateApplier $applier built on first delivery */
    public function __construct(private string $environment, private \Closure $applier)
    {
    }

    public function id(): string
    {
        return self::SOURCE . '/' . $this->environment . '/subscriptions.' . self::VERSION;
    }

    public function eventTypes(): array
    {
        return SubscriptionContract::TYPES;
    }

    /** Subscribes for the environment and installs the kernel's full subscription view unless the owner configured one. */
    public function register(SubscriptionRegistry $registry, Config $config): void
    {
        // The whole map is written: consumer ids contain dots, which config keys would split.
        $recipients = (array) $config->get('cms.settings.aFina.minimisation.recipients', []);

        if (!isset($recipients[$this->id()])) {
            $recipients[$this->id()] = SubscriptionContract::MINIMISATION;
            $config->set('cms.settings.aFina.minimisation.recipients', $recipients);
        }

        $registry->register($this, '', $this->environment);
    }

    public function handle(IntegrationEvent $event): DeliveryOutcome
    {
        if (!SubscriptionContract::applies($event->event_type) || $event->source !== self::KERNEL_SOURCE) {
            return DeliveryOutcome::succeeded(['skipped' => 'not_handled']);
        }

        foreach (self::NEEDS[$event->event_type] as $member) {
            if (!array_key_exists($member, $event->payload)) {
                throw new PermanentIntegrationException("MINIMISATION_POLICY_MISSING: {$event->event_type} lacks {$member}.",
                    'aFinaSubscriptions::global.remedy_minimisation');
            }
        }

        if ($event->payload['environment'] !== $this->environment) {
            return DeliveryOutcome::succeeded(['skipped' => 'other_environment']);
        }

        if ($event->connection_id === null || $event->connection_id === '') {
            return DeliveryOutcome::succeeded(['skipped' => 'no_connection']);
        }

        try {
            $applier = ($this->applier)();

            return DeliveryOutcome::succeeded(match ($event->event_type) {
                SubscriptionContract::CHANGED => $applier->changed($event),
                SubscriptionContract::INVOICE_PAID => $applier->invoicePaid($event),
                default => $applier->invoiceFailed($event),
            });
        } catch (InvalidPlanConfig $e) {
            throw new PermanentIntegrationException($e->getMessage(), 'aFinaSubscriptions::global.remedy_config', $e);
        }
    }
}
