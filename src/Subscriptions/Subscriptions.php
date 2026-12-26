<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

use Carbon\Carbon;
use Elcreator\aFina\Commerce\PostalAddress;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Subscriptions\SubscriptionContract;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Finance\Data\ExecutionContext;
use Elcreator\aFina\Finance\Data\OutcomeStatus;
use Elcreator\aFina\Finance\Data\SubscriptionResult;
use Elcreator\aFina\Finance\Subscriptions\RecurringPayments;
use Elcreator\aFinaSubscriptions\Addresses\PayerAddresses;
use Elcreator\aFinaSubscriptions\Events\UserId;
use Elcreator\aFinaSubscriptions\Members\Members;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Plans\PriceRefs;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Elcreator\aFinaSubscriptions\Withdrawal\WithdrawalConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Subscription commands: checkout, plan change, cancel and resume. Policy lives here (who may change what, now
 * or at the period end); the provider is called only through aFina's RecurringPayments, with keys derived from
 * the subscription and its revision, so a double click never charges twice. Commands never write the state: it
 * changes when the provider's state arrives as SubscriptionChanged (StateApplier).
 */
final class Subscriptions
{
    /** How far a consent time may lie ahead of the server clock, and how old it may be. */
    public const CONSENT_SKEW_SECONDS = 300;
    public const CONSENT_MAX_AGE_MINUTES = 1440;

    /**
     * @param \Closure(): RecurringPayments $recurring
     * @param \Closure(): ConnectionRepository $connections
     */
    public function __construct(
        private PlanCatalog $plans,
        private PriceRefs $prices,
        private SubscriptionStore $store,
        private Consents $consents,
        private Settings $settings,
        private Clock $clock,
        private \Closure $recurring,
        private \Closure $connections,
        private Members $members,
        private Checkouts $checkouts,
        private PayerAddresses $addresses,
    ) {
    }

    /**
     * Opens a hosted checkout for a new subscription. Access starts only once the provider reports the first
     * invoice paid, never on the customer's return.
     *
     * @param string $intentKey the form's key of this checkout intent (1 to 64 of A-Z a-z 0-9 . _ : -): a repeat returns the same page
     * @param PostalAddress|null $address the payer's address for the orders of the periods; while aFina requires one
     *        (Addresses\AddressRule), nothing is opened without a complete one (`address_required`)
     * @throws SubscriptionRefused
     */
    public function checkout(int $userId, string $planCode, string $environment, WithdrawalConsent $consent, string $successUrl, string $cancelUrl,
        string $intentKey, ?PostalAddress $address = null): CommandResult
    {
        $this->enabled();

        // The same id the events carry: one they would refuse never opens a checkout.
        if (!UserId::valid((string) $userId)) {
            throw new SubscriptionRefused('invalid_user');
        }

        if (!in_array($environment, ['live', 'test'], true)) {
            throw new SubscriptionRefused('invalid_environment');
        }

        if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/D', $intentKey)) {
            throw new SubscriptionRefused('invalid_intent');
        }

        $plan = $this->plans->get($planCode) ?? throw new SubscriptionRefused('unknown_plan');
        $connectionId = $this->settings->connectionFor($environment) ?? throw new SubscriptionRefused('no_connection');
        $priceRef = $this->prices->priceOf($plan, $connectionId, $environment) ?? throw new SubscriptionRefused('unmapped_price');
        $this->checkConsent($consent);

        if ($this->addresses->required() && ($missing = PayerAddresses::missing($address)) !== []) {
            throw new SubscriptionRefused('address_required', missing: $missing);
        }

        $user = (string) $userId;

        $now = $this->clock->now();

        [$row, $callId] = DB::transaction(function () use ($user, $environment, $intentKey, $plan, $connectionId, $consent, $now, $address): array {
            // The member, then the member's checkout: one open checkout per member and environment.
            $this->members->lock($environment, $user);
            $checkout = $this->checkouts->lock($environment, $user);
            $existing = DB::table(SubscriptionStore::TABLE)->where('environment', $environment)->where('local_user_id', $user)
                ->where('intent_key', $intentKey)->lockForUpdate()->first();
            $open = Checkouts::open($checkout, $now);

            if ($existing !== null) {
                if ($open === (int) $existing->id && $existing->status === Status::INCOMPLETE && $existing->subscription_ref === null) {
                    if ($existing->plan_code !== $plan->code || $existing->connection_id !== $connectionId) {
                        throw new SubscriptionRefused('intent_conflict');
                    }

                    $this->keepAddress((int) $existing->id, $address);

                    return [$existing, $this->checkouts->calling((int) $existing->id, $now)];
                }

                // Its checkout expired or the provider concluded it: the intent is spent, and a new attempt passes the
                // checks below as a new row with its own provider key. A refusal rolls this back.
                $this->store->update($existing, ['intent_key' => null]);
            }

            $pending = $open === null ? null : $this->store->find($open);

            if ($pending !== null && $pending->status === Status::INCOMPLETE && $pending->subscription_ref === null) {
                // Another form of the same checkout gets the same provider session, never a second one.
                if ($pending->plan_code !== $plan->code || $pending->connection_id !== $connectionId) {
                    throw new SubscriptionRefused('checkout_open');
                }

                $this->keepAddress((int) $pending->id, $address);

                return [$pending, $this->checkouts->calling((int) $pending->id, $now)];
            }

            foreach ($this->store->forUser($environment, $user, true) as $other) {
                if (Status::grantsAccess((string) $other->status) || ($other->status === Status::INCOMPLETE && $other->subscription_ref !== null)) {
                    throw new SubscriptionRefused('already_subscribed');
                }

                // Ended here, but the provider can still bill it (only its dunning ends billing): a second one would bill twice.
                if (self::canStillBill($other, $now)) {
                    throw new SubscriptionRefused('billing_active');
                }
            }

            $id = DB::table(SubscriptionStore::TABLE)->insertGetId([
                'uuid' => (string) Str::uuid(),
                'environment' => $environment,
                'local_user_id' => $user,
                'connection_id' => $connectionId,
                'intent_key' => $intentKey,
                'plan_code' => $plan->code,
                'status' => Status::INCOMPLETE,
                'revision' => 1,
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);
            $row = $this->store->find($id);
            $this->consents->record($row, $consent, $this->settings->withdrawalDays, $this->settings->subscriptionMode, PayerAddresses::country($address));
            $this->addresses->store($id, $address);
            $this->checkouts->start($checkout, $id, $plan->code, Time::addMinutes($now, $this->settings->checkoutTtlMinutes));

            return [$row, $this->checkouts->calling($id, $now)];
        }, 3);

        $answer = ($this->recurring)()->checkout($this->context($row, 'evo-web-user:' . $user), (string) $row->uuid, $priceRef, $successUrl, $cancelUrl,
            'afsub.checkout:' . $row->uuid, null, 1, ['plan' => $plan->code]);
        $expires = $answer->expiresAt !== null ? Timestamp::format($answer->expiresAt) : ($answer->evidence['expires_at'] ?? null);

        $known = is_string($expires) && Time::valid($expires);

        if ($known) {
            $this->checkouts->extendTo((int) $row->id, Time::canonical($expires));
        }

        if ($answer->status === OutcomeStatus::REJECTED) {
            $this->checkouts->release((int) $row->id);
        }

        // After a throw the call stays recorded: its lost answer may have opened a session.
        $this->checkouts->answered((int) $row->id, $callId, $known || $answer->status === OutcomeStatus::REJECTED, $answer->checkoutRef, $this->clock->now());

        return match ($answer->status) {
            OutcomeStatus::REJECTED => throw new SubscriptionRefused('provider_rejected', $answer->errorCode),
            OutcomeStatus::PENDING, OutcomeStatus::CONFIRMED => new CommandResult(CommandResult::CHECKOUT, 'pending', (string) $row->uuid, $answer->redirectUrl),
            default => new CommandResult(CommandResult::CHECKOUT, 'unknown', (string) $row->uuid),
        };
    }

    /** A later form of the same open checkout: the buyer's country follows the address only when that one is kept. */
    private function keepAddress(int $subscriptionId, ?PostalAddress $address): void
    {
        if ($this->addresses->store($subscriptionId, $address) && $address !== null) {
            $this->consents->buyer($subscriptionId, PayerAddresses::country($address));
        }
    }

    /**
     * Expires at the provider the sessions of the user's checkouts that may still be paid, where the provider can, so
     * an erasure need not leave them for review. Each attempt has its own key: an unclear answer stays with its key.
     */
    public function expireCheckouts(string $userId, string $actorId): void
    {
        $rows = DB::table(SubscriptionStore::TABLE)->where('local_user_id', $userId)->whereNull('erased_at')->where('status', Status::INCOMPLETE)
            ->whereNull('subscription_ref')->whereNotNull('checkout_ref')->orderBy('id')->get();

        foreach ($rows as $row) {
            $checkout = DB::table(Checkouts::TABLE)->where('subscription_id', $row->id)->first();

            if (!Checkouts::unsettled((int) $row->id) && ($checkout === null || Checkouts::open($checkout, $this->clock->now()) === null)) {
                continue;
            }

            try {
                $context = $this->context($row, $actorId);
                $recurring = ($this->recurring)();

                if ($recurring->canExpireCheckout($context) && $recurring->expireCheckout($context, (string) $row->checkout_ref,
                    'afsub.checkout-expire:' . $row->uuid . ':' . Str::uuid())->status === OutcomeStatus::CONFIRMED) {
                    $this->checkouts->expired((int) $row->id);
                }
            } catch (\Throwable) {
                // Not expired: the erasure leaves it for review.
            }
        }
    }

    /**
     * Moves the subscription to another plan: a higher level, or a longer interval of the same level, now with a
     * prorated invoice by the provider, which with upgrade.grant_on = paid and a capable provider moves the price only
     * once that invoice is paid (a second upgrade waits for it); a lower one at the period end, scheduled at the provider. Choosing the
     * current plan while a change is scheduled drops that change.
     *
     * @throws SubscriptionRefused
     */
    public function changePlan(string $subscriptionId, string $planCode, string $actorId): CommandResult
    {
        $this->enabled();
        $row = $this->linked($subscriptionId);

        if ($row->status !== Status::ACTIVE) {
            throw new SubscriptionRefused(match ((string) $row->status) {
                Status::CANCELED => 'resume_first',
                Status::PAST_DUE, Status::GRACE => 'past_due',
                default => 'not_changeable',
            });
        }

        $current = $this->plans->get($row->plan_code) ?? throw new SubscriptionRefused('unknown_current_plan');
        $target = $this->plans->get($planCode) ?? throw new SubscriptionRefused('unknown_plan');

        if ($target->currency !== $current->currency) {
            throw new SubscriptionRefused('currency_mismatch');
        }

        $connectionId = (string) $row->connection_id;
        $environment = (string) $row->environment;
        $price = $this->prices->priceOf($target, $connectionId, $environment) ?? throw new SubscriptionRefused('unmapped_price');
        $direction = $this->plans->direction($current, $target);
        $key = static fn (string $action) => 'afsub:' . $action . ':' . $row->uuid . ':' . $row->revision . ':' . $target->code;
        $context = $this->context($row, $actorId);
        $recurring = ($this->recurring)();

        if ($direction === 0) {
            if ($row->pending_price_ref === null) {
                throw new SubscriptionRefused('same_plan');
            }

            return $this->result(CommandResult::DROP_SCHEDULED_CHANGE, $row,
                $recurring->changePriceNow($context, (string) $row->subscription_ref, (string) $row->price_ref, $key('drop')));
        }

        if ($direction > 0) {
            if ($row->pending_update_ref !== null) {
                throw new SubscriptionRefused('upgrade_pending');
            }

            // The provider moves the price only once the prorated top-up is paid (K51b); else the level waits for it here.
            $whenPaid = $this->settings->grantOn === 'paid' && $recurring->canChangePriceWhenPaid($context);

            return $this->result(CommandResult::CHANGE_NOW, $row,
                $recurring->changePriceNow($context, (string) $row->subscription_ref, $price, $key($whenPaid ? 'paid' : 'now'), $whenPaid));
        }

        if ($row->pending_plan_code === $target->code) {
            return new CommandResult(CommandResult::CHANGE_AT_PERIOD_END, 'confirmed', (string) $row->uuid);
        }

        return $this->result(CommandResult::CHANGE_AT_PERIOD_END, $row,
            $recurring->schedulePriceChange($context, (string) $row->subscription_ref, $price, $key('later')));
    }

    /**
     * Cancels at the period end (access stays until then) or now (access ends with the provider's state).
     * No money is returned here.
     *
     * @throws SubscriptionRefused
     */
    public function cancel(string $subscriptionId, bool $atPeriodEnd, string $actorId): CommandResult
    {
        $this->enabled();
        $row = $this->linked($subscriptionId);
        $allowed = $atPeriodEnd ? [Status::ACTIVE] : [Status::ACTIVE, Status::CANCELED, Status::PAST_DUE, Status::INCOMPLETE];

        if ($row->status === Status::ENDED && self::canStillBill($row, $this->clock->now())) {
            // Ended here while the provider still bills it: the member may stop that billing, now or (while the
            // provider reports it active) at its period end.
            if ($atPeriodEnd && (bool) $row->cancel_at_period_end) {
                throw new SubscriptionRefused('already_canceled');
            }

            if ($atPeriodEnd && $row->provider_status !== SubscriptionContract::ACTIVE) {
                throw new SubscriptionRefused('not_cancelable');
            }
        } elseif (!in_array($row->status, $allowed, true)) {
            throw new SubscriptionRefused($row->status === Status::CANCELED ? 'already_canceled' : 'not_cancelable');
        }

        $action = $atPeriodEnd ? CommandResult::CANCEL_AT_PERIOD_END : CommandResult::CANCEL_NOW;

        return $this->result($action, $row, ($this->recurring)()->cancel($this->context($row, $actorId), (string) $row->subscription_ref, $atPeriodEnd,
            'afsub:' . $action . ':' . $row->uuid . ':' . $row->revision));
    }

    /** Takes back a cancel at the period end before that end. @throws SubscriptionRefused */
    public function resume(string $subscriptionId, string $actorId): CommandResult
    {
        $this->enabled();
        $row = $this->linked($subscriptionId);

        if ($row->status !== Status::CANCELED || !(bool) $row->cancel_at_period_end) {
            throw new SubscriptionRefused('not_canceled');
        }

        return $this->result(CommandResult::RESUME, $row, ($this->recurring)()->resume($this->context($row, $actorId), (string) $row->subscription_ref,
            'afsub:resume:' . $row->uuid . ':' . $row->revision));
    }

    /**
     * The subscriptions of a user, newest first, without provider credentials or customer data.
     *
     * @return list<array<string, mixed>>
     */
    public function forUser(string $environment, int $userId): array
    {
        return array_map(fn (object $row) => [
            'id' => (string) $row->uuid,
            'plan' => $row->plan_code,
            'level' => Status::grantsAccess((string) $row->status) ? $this->plans->get($row->granted_plan_code)?->level : null,
            'status' => (string) $row->status,
            'current_period_end' => $row->current_period_end,
            'cancel_at_period_end' => (bool) $row->cancel_at_period_end,
            'pending_plan' => $row->pending_plan_code,
            'pending_effective_at' => $row->pending_effective_at,
            'pending_upgrade' => $row->pending_update_plan_code,
            'grace_until' => in_array($row->status, Status::DUNNING, true) ? $row->grace_until : null,
            'ended_at' => $row->ended_at,
        ], array_reverse($this->store->forUser($environment, (string) $userId)));
    }

    /** The digital-content waiver: LB-EU-CRD-16-M, LB-SK-CONSUMER-19-1-M (docs/legal-basis.md). */
    private function checkConsent(WithdrawalConsent $consent): void
    {
        if (!$consent->accepted) {
            throw new SubscriptionRefused('withdrawal_consent_required');
        }

        if ($consent->textVersion !== $this->settings->withdrawalTextVersion) {
            throw new SubscriptionRefused('withdrawal_text_outdated');
        }

        $now = $this->clock->now();

        if (!Time::valid($consent->acceptedAt) || strcmp($consent->acceptedAt, Time::addMinutes($now, intdiv(self::CONSENT_SKEW_SECONDS, 60))) > 0
            || strcmp($consent->acceptedAt, Time::addMinutes($now, -self::CONSENT_MAX_AGE_MINUTES)) < 0) {
            throw new SubscriptionRefused('invalid_consent_time');
        }
    }

    /** The provider can still bill it: linked, not canceled there, and no cancel at a period end that has passed. */
    private static function canStillBill(object $row, string $now): bool
    {
        $stopped = (bool) $row->cancel_at_period_end && $row->current_period_end !== null && strcmp($now, (string) $row->current_period_end) >= 0;

        return $row->subscription_ref !== null && $row->provider_status !== null && $row->provider_status !== SubscriptionContract::CANCELED && !$stopped;
    }

    private function linked(string $subscriptionId): object
    {
        $row = $this->store->findByUuid($subscriptionId) ?? throw new SubscriptionRefused('not_found');

        if ($row->subscription_ref === null) {
            throw new SubscriptionRefused('not_linked');
        }

        return $row;
    }

    private function enabled(): void
    {
        if (!$this->settings->enabled) {
            throw new SubscriptionRefused('disabled');
        }
    }

    private function context(object $row, string $actorId): ExecutionContext
    {
        $connection = ($this->connections)()->get((string) $row->connection_id);

        return new ExecutionContext((string) $row->environment, $connection->id(), $connection->accountKey(), IntegrationEvent::newId(), substr($actorId, 0, 64));
    }

    private function result(string $action, object $row, SubscriptionResult $answer): CommandResult
    {
        return match ($answer->status) {
            OutcomeStatus::REJECTED => throw new SubscriptionRefused('provider_rejected', $answer->errorCode),
            OutcomeStatus::CONFIRMED => new CommandResult($action, 'confirmed', (string) $row->uuid),
            OutcomeStatus::PENDING => new CommandResult($action, 'pending', (string) $row->uuid),
            default => new CommandResult($action, 'unknown', (string) $row->uuid),
        };
    }
}
