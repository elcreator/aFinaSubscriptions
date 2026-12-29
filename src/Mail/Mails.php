<?php

namespace Elcreator\aFinaSubscriptions\Mail;

use Carbon\Carbon;
use Elcreator\aFina\Finance\Subscriptions\SubscriptionInvoices;
use Elcreator\aFinaSubscriptions\History\History;
use Elcreator\aFinaSubscriptions\aFinaSubscriptionsServiceProvider;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\SCommerce\SCommercePeriodOrders;
use Elcreator\aFinaSubscriptions\Settings;
use Elcreator\aFinaSubscriptions\State\Status;
use Elcreator\aFinaSubscriptions\Subscriptions\ConcurrentChange;
use Elcreator\aFinaSubscriptions\Subscriptions\ErasedMeanwhile;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionStore;
use Elcreator\aFinaSubscriptions\Support\Amount;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Elcreator\aFinaSubscriptions\Support\Time;
use Elcreator\aFinaSubscriptions\Withdrawal\Consents;
use Illuminate\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Mails to members (afsub_mails), each once per subscription, kind and occasion (`ref`):
 *
 * - `dunning`: a renewal failed. One per configured day of `mails.dunning_days` (0 and 3 by default), counted from the
 *   start of the failure series; ref `<series start>#<day>`. After missed ticks or a mailer outage only the latest due day
 *   goes out.
 * - `cancel`: a cancel at the period end was confirmed by the provider; ref `h<history id>` of that change, so a
 *   cancel after a resume is confirmed again.
 * - `consent`: the confirmation of the withdrawal consent on a durable medium (LB-SK-CONSUMER-17-12-B), sent when R01's
 *   outbox fires `aFinaSubscriptions.ConsentRecorded`; ref `consent`.
 * - `refunded`: a refund this package sent was confirmed: the amount, full or partial, when the bank usually credits
 *   it, that access ended and the credits taken back; ref the aFina refund id. Not for a refund of a request.
 * - `refund_decided`: a refund request of this package was decided: approved with the amount and the bank delay (not
 *   when the provider refused the refund), or rejected with the manager's reason; ref the request id.
 * - `refund_failed`, `cancel_failed`: to the operator, not the member. A refund that failed after it ended access, or
 *   a provider cancel that did not go through; ref `<refund id>#<attempt>`, so each failed attempt is told once.
 *
 * A mail is claimed with a lease before it is sent and counts as sent only after the mailer returned. A failure keeps
 * it pending with a code or the exception class and a back-off; so does a lost answer of the mail server, as a second mail
 * is better than none. A mail whose occasion passed before it went out (the member
 * paid, the cancel was taken back) is skipped.
 */
final class Mails
{
    public const TABLE = 'afsub_mails';

    public const DUNNING = 'dunning';
    public const CANCEL = 'cancel';
    public const CONSENT = 'consent';
    public const REFUND_FAILED = 'refund_failed';
    public const CANCEL_FAILED = 'cancel_failed';
    public const REFUNDED = 'refunded';
    public const REFUND_DECIDED = 'refund_decided';
    /** Mails to the operator: the address of the settings or the site's sender, never the member. */
    public const OPERATOR = [self::REFUND_FAILED, self::CANCEL_FAILED];

    public const PENDING = 'pending';
    public const SENT = 'sent';
    public const SKIPPED = 'skipped';

    public const LEASE_MINUTES = 10;
    public const MAX_BACKOFF_MINUTES = 60;

    /**
     * @param \Closure(): Mailer $mailer
     * @param \Closure(): Recipients $recipients
     * @param (\Closure(): ?PackageMailer)|null $afina null, or an answer of null, with an aFina that sends no mails of packages
     */
    public function __construct(
        private SubscriptionStore $store,
        private PlanCatalog $plans,
        private Consents $consents,
        private Settings $settings,
        private Clock $clock,
        private \Closure $mailer,
        private \Closure $recipients,
        private ?\Closure $afina = null,
    ) {
    }

    /**
     * Makes a mail due once; a repeat of the same subscription, kind and ref adds nothing.
     *
     * @param array<string, scalar|null>|null $data what the mail tells, kept with it
     */
    public function queue(int $subscriptionId, string $kind, string $ref, ?array $data = null): bool
    {
        if (!$this->enabled($kind)) {
            return false;
        }

        // Under the subscription lock, as the erasure that deletes pending mails: an erased subscription gets none.
        return DB::transaction(function () use ($subscriptionId, $kind, $ref, $data): bool {
            try {
                $this->store->lockLive($subscriptionId);
            } catch (ErasedMeanwhile|ConcurrentChange) {
                return false;
            }

            $now = Carbon::now();

            return DB::table(self::TABLE)->insertOrIgnore(['subscription_id' => $subscriptionId, 'kind' => $kind, 'ref' => substr($ref, 0, 64),
                'status' => self::PENDING, 'attempts' => 0, 'data' => $data === null ? null : json_encode($data, JSON_UNESCAPED_UNICODE),
                'created_at' => $now, 'updated_at' => $now]) > 0;
        }, 3);
    }

    /** Whether mails of the kind go out: all mails on, and the members' or the operator's. */
    public function enabled(string $kind): bool
    {
        return $this->settings->mailsEnabled && (in_array($kind, self::OPERATOR, true) ? $this->settings->operatorMails : $this->settings->memberMails);
    }

    /** Queues the dunning mails that fell due; from the tick. @return int mails queued */
    public function schedule(int $limit = 100): int
    {
        if (!$this->enabled(self::DUNNING) || $this->settings->dunningDays === []) {
            return 0;
        }

        $now = $this->clock->now();
        $count = 0;
        // Every subscription in dunning is looked at on each tick (there are few); at most $limit mails are queued.
        $rows = DB::table(SubscriptionStore::TABLE)->whereIn('status', Status::DUNNING)->whereNotNull('grace_until')->where('grace_until', '>', $now)
            ->lazyById(200);

        foreach ($rows as $row) {
            if ($count >= $limit) {
                break;
            }

            $start = Time::earliest($row->past_due_since, $row->failing_since);

            if ($start === null) {
                continue;
            }

            $due = null;

            foreach ($this->settings->dunningDays as $day) {
                if (strcmp($now, Time::addDays((string) $start, $day)) >= 0) {
                    $due = $day;
                }
            }

            if ($due !== null && !$this->sentOrQueuedAfter((int) $row->id, (string) $start, $due)) {
                $count += $this->queue((int) $row->id, self::DUNNING, $start . '#' . $due) ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * Queues an operator mail for each refund that failed after it ended access and each provider cancel that did not
     * go through, once per attempt; from the tick, after Refunds::settleFailures().
     *
     * @return int mails queued
     */
    public function alertOperator(int $limit = 100): int
    {
        if (!$this->enabled(self::REFUND_FAILED)) {
            return 0;
        }

        $count = 0;
        $failed = DB::table(Refunds::TABLE)->where(static fn ($q) => $q->where(static fn ($r) => $r->where('status', 'failed')->whereNotNull('ended_access_at'))
            ->orWhereIn('provider_cancel', Refunds::CANCEL_FAILED))
            ->whereNotIn('subscription_id', DB::table(SubscriptionStore::TABLE)->select('id')->whereNotNull('erased_at'))->lazyById(200);

        foreach ($failed as $refund) {
            if ($count >= $limit) {
                break;
            }

            if ($refund->status === 'failed' && $refund->ended_access_at !== null) {
                $count += $this->queue((int) $refund->subscription_id, self::REFUND_FAILED, $refund->id . '#' . $refund->attempt) ? 1 : 0;
            }

            if (in_array($refund->provider_cancel, Refunds::CANCEL_FAILED, true)) {
                $count += $this->queue((int) $refund->subscription_id, self::CANCEL_FAILED, $refund->id . '#' . $refund->cancel_attempt) ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * Sends due mails: all, or those of one subscription (and kind).
     *
     * @return int mails sent
     */
    public function deliver(?int $subscriptionId = null, ?string $kind = null, int $limit = 50): int
    {
        $now = $this->clock->now();
        $rows = $this->claimable($now)->when($subscriptionId !== null, static fn ($q) => $q->where('subscription_id', $subscriptionId))
            ->when($kind !== null, static fn ($q) => $q->where('kind', $kind))->orderBy('id')->limit($limit)->get();
        $count = 0;

        foreach ($rows as $row) {
            $claimed = $this->claimable($now)->where('id', $row->id)->where('attempts', $row->attempts)
                ->update(['attempts' => (int) $row->attempts + 1, 'lease_until' => Time::addMinutes($now, self::LEASE_MINUTES), 'updated_at' => Carbon::now()]);

            if ($claimed === 1 && $this->send($row, (int) $row->attempts + 1)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The listener of `aFinaSubscriptions.ConsentRecorded`: sends the confirmation once. Throws unless it is sent, so
     * R01's outbox keeps the confirmation pending and retries it.
     *
     * @param array<string, mixed> $confirmation Consents::confirmation()
     * @throws MailNotSent
     */
    public function consentRecorded(array $confirmation): void
    {
        $row = $this->store->findByUuid((string) ($confirmation['subscription_id'] ?? '')) ?? throw new MailNotSent('unknown_subscription');
        $this->queue((int) $row->id, self::CONSENT, 'consent');
        $this->deliver((int) $row->id, self::CONSENT);
        $mail = DB::table(self::TABLE)->where('subscription_id', $row->id)->where('kind', self::CONSENT)->where('ref', 'consent')->first();

        if ($mail?->status !== self::SENT) {
            throw new MailNotSent($mail === null ? 'mails_disabled' : (string) ($mail->error ?? $mail->status));
        }
    }

    /** @return list<object> mails of a subscription, oldest first */
    public function of(int $subscriptionId): array
    {
        return DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->orderBy('id')->get()->all();
    }

    /** Mails that could not be sent yet after a try. */
    public function failing(): int
    {
        return DB::table(self::TABLE)->where('status', self::PENDING)->where('attempts', '>', 0)->count();
    }

    private function send(object $mail, int $attempt): bool
    {
        // Under the subscription lock until the mailer returned: an erasure waits for a mail going out, and a mail
        // claimed before an erasure that deleted it is not sent after it. Run once: a retry could send it twice.
        return DB::transaction(function () use ($mail, $attempt): bool {
            try {
                $row = $this->store->lockLive((int) $mail->subscription_id);
            } catch (ErasedMeanwhile|ConcurrentChange) {
                $row = null;
            }

            if (!DB::table(self::TABLE)->where('id', $mail->id)->where('status', self::PENDING)->exists()) {
                return false;
            }

            $message = $row === null ? null : $this->compose($mail, $row);

            if ($message === null) {
                $this->finish($mail, self::SKIPPED, null);

                return false;
            }

            try {
                $to = in_array($mail->kind, self::OPERATOR, true) ? $this->operator()
                    : ($this->recipients)()->email((string) $row->environment, (string) $row->local_user_id);

                if ($to === null) {
                    throw new MailNotSent('no_recipient');
                }

                $this->handOver($mail, (string) $row->environment, $to, $message);
            } catch (\Throwable $e) {
                // Only a code or the exception class: a message may carry the address.
                DB::table(self::TABLE)->where('id', $mail->id)->update([
                    'lease_until' => Time::addMinutes($this->clock->now(), min(self::MAX_BACKOFF_MINUTES, 2 ** min($attempt - 1, 10))),
                    'error' => substr($e instanceof MailNotSent ? $e->reason : $e::class, 0, 191),
                    'updated_at' => Carbon::now(),
                ]);

                return false;
            }

            $this->finish($mail, self::SENT, $this->clock->now());

            return true;
        }, 1);
    }

    /**
     * To the mailer the site bound itself, else through aFina, else with EVO's own mail.
     *
     * @param array{0: string, 1: string, 2?: array{source: string, type: string, id: string}|null} $message
     */
    private function handOver(object $mail, string $environment, string $to, array $message): void
    {
        $mailer = ($this->mailer)();
        $afina = $mailer instanceof EvoMailer && $this->afina !== null ? ($this->afina)() : null;

        $afina !== null ? $afina->send((string) $mail->kind, (int) $mail->id, $environment, $to, $message[0], $message[1], $message[2] ?? null)
            : $mailer->send($to, $message[0], $message[1]);
    }

    /**
     * The order of a consent. The consent keeps no type, so it is known only for the two writers of this package.
     *
     * @param array<string, mixed> $consent Consents::confirmation()
     * @return array{source: string, type: string, id: string}|null
     */
    private static function order(array $consent): ?array
    {
        $type = match ($consent['order_source']) {
            SCommercePeriodOrders::SOURCE => SCommercePeriodOrders::TYPE,
            SubscriptionInvoices::COMMERCE_SOURCE => SubscriptionInvoices::PERIOD_TYPE,
            default => null,
        };

        return $type === null ? null : ['source' => (string) $consent['order_source'], 'type' => $type, 'id' => (string) $consent['order_id']];
    }

    /**
     * The subject, the body and the order if it is known, or null when the occasion passed: the member paid, a later dunning mail is due, the cancel
     * was taken back, or the consent evidence is gone.
     *
     * @return array{0: string, 1: string, 2?: array{source: string, type: string, id: string}|null}|null
     */
    private function compose(object $mail, object $row): ?array
    {
        $plan = $this->plans->get($row->granted_plan_code ?? $row->plan_code);
        $replace = [
            'site' => self::site(),
            'plan' => $plan?->title ?? (string) $row->plan_code,
            'account' => $this->settings->accountUrl,
            'period_end' => self::shown($row->current_period_end),
            'grace_until' => self::shown($row->grace_until),
        ];

        switch ($mail->kind) {
            case self::DUNNING:
                // A later dunning mail supersedes this one, also when both were held back by a mailer outage.
                if (!in_array($row->status, Status::DUNNING, true)
                    || DB::table(self::TABLE)->where('subscription_id', $mail->subscription_id)->where('kind', self::DUNNING)->where('id', '>', $mail->id)->exists()) {
                    return null;
                }

                return [self::text('mail_dunning_subject', $replace), self::text('mail_dunning_body', $replace)];

            case self::CANCEL:
                // A status change after this cancel (a resume, maybe a new cancel with its own mail) supersedes it.
                if ($row->status !== Status::CANCELED || !(bool) $row->cancel_at_period_end
                    || DB::table(History::TABLE)->where('subscription_id', $mail->subscription_id)->where('kind', History::STATUS)
                        ->where('id', '>', (int) substr((string) $mail->ref, 1))->exists()) {
                    return null;
                }

                return [self::text('mail_cancel_subject', $replace), self::text('mail_cancel_body', $replace)];

            case self::CONSENT:
                $consent = $this->consents->confirmation((int) $row->id);

                if ($consent === null || $consent['order_id'] === null) {
                    return null;
                }

                $consentPlan = $this->plans->get($consent['plan_code']);

                return [self::text('mail_consent_subject', $replace), self::text('mail_consent_body', [
                    'site' => $replace['site'],
                    'plan' => $consentPlan?->title ?? $consent['plan_code'],
                    'text' => self::text(substr($consent['text_key'], strlen('aFinaSubscriptions::global.')), $consent['text_replace']),
                    'version' => $consent['text_version'],
                    'accepted_at' => self::shown($consent['accepted_at'], true),
                    'days' => $consent['period_days'],
                    'order' => $consent['order_id'],
                ]), self::order($consent)];

            case self::REFUND_FAILED:
            case self::CANCEL_FAILED:
                [$refundId, $attempt] = array_pad(explode('#', (string) $mail->ref, 2), 2, '');
                $refund = DB::table(Refunds::TABLE)->where('id', (int) $refundId)->where('subscription_id', $row->id)->first();
                // Only while that attempt is still the failed one: a retry or a later state may have settled it.
                $still = $refund !== null && ($mail->kind === self::REFUND_FAILED
                    ? $refund->status === 'failed' && (string) $refund->attempt === $attempt
                    : in_array($refund->provider_cancel, Refunds::CANCEL_FAILED, true) && (string) $refund->cancel_attempt === $attempt);

                if (!$still) {
                    return null;
                }

                // No personal data: the member page shows who it is.
                $operator = ['site' => $replace['site'], 'plan' => $replace['plan'], 'subscription' => (string) $row->uuid,
                    'environment' => (string) $row->environment, 'link' => $this->memberUrl((string) $row->uuid),
                    'code' => (string) ($mail->kind === self::REFUND_FAILED ? $refund->error_code : $refund->provider_cancel)];

                return [self::text('mail_' . $mail->kind . '_subject', $operator), self::text('mail_' . $mail->kind . '_body', $operator)];

            case self::REFUNDED:
                $data = (array) json_decode((string) $mail->data, true);
                $refund = ['site' => $replace['site'], 'plan' => $replace['plan'], 'amount' => self::money((int) ($data['amount_minor'] ?? 0), (string) ($data['currency'] ?? '')),
                    'bank' => self::bankDelay((int) ($data['bank_days'] ?? 0))];
                $body = self::text(($data['full'] ?? false) ? 'mail_refunded_body_full' : 'mail_refunded_body_partial', $refund);

                if ($row->revoked_at !== null) {
                    $body .= "\n\n" . self::text('mail_refunded_access', ['ended_at' => self::shown($row->revoked_at)]);
                }

                foreach ((array) ($data['credits'] ?? []) as $kind => $units) {
                    $body .= "\n" . self::text('mail_refunded_credits', ['count' => (int) $units, 'kind' => (string) $kind]);
                }

                return [self::text('mail_refunded_subject', $refund), $body];

            case self::REFUND_DECIDED:
                $data = (array) json_decode((string) $mail->data, true);
                $decided = ['site' => $replace['site'], 'plan' => $replace['plan'], 'amount' => self::money((int) ($data['amount_minor'] ?? 0), (string) ($data['currency'] ?? '')),
                    'bank' => self::bankDelay((int) ($data['bank_days'] ?? 0)), 'reason' => (string) ($data['reason'] ?? '')];
                $approved = ($data['decision'] ?? null) === 'approved';

                return [self::text($approved ? 'mail_refund_approved_subject' : 'mail_refund_rejected_subject', $decided),
                    self::text($approved ? 'mail_refund_approved_body' : 'mail_refund_rejected_body', $decided)];

            default:
                return null;
        }
    }

    /** When the bank usually credits a refund, worded by aFina (refund_bank_delay) where its lines are loaded. */
    private static function bankDelay(int $days): string
    {
        if ($days <= 0) {
            return '';
        }

        $kernel = (string) Container::getInstance()->make('translator')->get('aFina::global.refund_bank_delay', ['days' => $days]);

        return $kernel !== 'aFina::global.refund_bank_delay' ? $kernel : self::text('mail_refund_bank_delay', ['days' => $days]);
    }

    private static function money(int $minor, string $currency): string
    {
        return Amount::format($minor, $currency);
    }

    /** The operator's address: the package setting, else the site's sender. */
    private function operator(): string
    {
        if ($this->settings->operatorEmail !== '') {
            return $this->settings->operatorEmail;
        }

        try {
            $sender = trim((string) evo()->getConfig('emailsender', ''));
        } catch (\Throwable) {
            $sender = '';
        }

        return filter_var($sender, FILTER_VALIDATE_EMAIL) ? $sender : throw new MailNotSent('no_operator');
    }

    /** The member page in the manager module; the setting, else the site's manager URL. */
    private function memberUrl(string $uuid): string
    {
        $base = $this->settings->managerUrl !== '' ? $this->settings->managerUrl : (defined('MODX_MANAGER_URL') ? (string) MODX_MANAGER_URL : '');

        return $base . 'modules/' . md5(aFinaSubscriptionsServiceProvider::NAME) . '?' . http_build_query(['member' => $uuid]);
    }

    private function finish(object $mail, string $status, ?string $sentAt): void
    {
        DB::table(self::TABLE)->where('id', $mail->id)->update(['status' => $status, 'sent_at' => $sentAt, 'lease_until' => null,
            'error' => null, 'updated_at' => Carbon::now()]);
    }

    /**
     * Whether a dunning mail of this series for $day or a later day already exists. A mail of a start at or after $start
     * belongs to this series: the start moves earlier when a failed attempt is reported after the past-due state.
     */
    private function sentOrQueuedAfter(int $subscriptionId, string $start, int $day): bool
    {
        foreach (DB::table(self::TABLE)->where('subscription_id', $subscriptionId)->where('kind', self::DUNNING)->pluck('ref') as $ref) {
            [$from, $sent] = array_pad(explode('#', (string) $ref, 2), 2, '');

            if (strcmp($from, $start) >= 0 && (int) $sent >= $day) {
                return true;
            }
        }

        return false;
    }

    private function claimable(string $now): Builder
    {
        return DB::table(self::TABLE)->where('status', self::PENDING)
            ->where(static fn ($q) => $q->whereNull('lease_until')->orWhere('lease_until', '<=', $now));
    }

    /** @param array<string, mixed> $replace */
    private static function text(string $key, array $replace): string
    {
        return (string) Container::getInstance()->make('translator')->get('aFinaSubscriptions::global.' . $key, $replace);
    }

    /** A stored time as the date (and time) a mail shows, in UTC; empty when unknown. */
    private static function shown(?string $time, bool $withTime = false): string
    {
        if ($time === null || !Time::valid($time)) {
            return '';
        }

        return substr($time, 0, 10) . ($withTime ? ' ' . substr($time, 11, 5) . ' UTC' : '');
    }

    private static function site(): string
    {
        try {
            return (string) evo()->getConfig('site_name', '');
        } catch (\Throwable) {
            return '';
        }
    }
}
