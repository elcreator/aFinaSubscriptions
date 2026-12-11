<?php

namespace Elcreator\aFinaSubscriptions\Events;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;

/**
 * Contract v1 of `MembershipLevelChanged`: a subscriber's level from subscriptions, published through the aFina
 * outbox when the level, the payment flag or the plan giving the level changes. Subject: entity type `member`, id `<environment>:<user id>`,
 * so one member's events share an aggregate and arrive in order; `revision` counts them per member.
 *
 * - `local_user_id` the web user id as digits; `environment` live or test (fan-out follows it);
 * - `level` the highest level the member's subscriptions give, absent when none does; `previous_level` likewise;
 * - `past_due` whether that access is kept only by a grace period (a renewal failed);
 * - `reason` one of REASONS; `revision` from 1; `changed_at` the provider time of the fact, or the deadline that
 *   passed (never the time it was processed);
 * - optional `subscription_id` (this package's subscription uuid), `plan_code`, `access_until` (when the access
 *   ends unless the member pays or resumes).
 */
final class MembershipContract
{
    public const TYPE = 'MembershipLevelChanged';
    public const VERSION = 1;
    public const ENTITY = 'member';

    public const SUBSCRIBED = 'subscribed';
    public const UPGRADED = 'upgraded';
    public const DOWNGRADED = 'downgraded';
    public const PAST_DUE = 'past_due';
    public const RECOVERED = 'recovered';
    public const ENDED = 'ended';
    public const GRACE_EXPIRED = 'grace_expired';
    /** Same level and payment flag, another plan or subscription gives it. */
    public const PLAN_CHANGED = 'plan_changed';
    public const REASONS = [self::SUBSCRIBED, self::UPGRADED, self::DOWNGRADED, self::PAST_DUE, self::RECOVERED, self::ENDED, self::GRACE_EXPIRED,
        self::PLAN_CHANGED];

    public const MEMBERS = ['local_user_id', 'environment', 'level', 'previous_level', 'past_due', 'reason', 'revision', 'changed_at',
        'subscription_id', 'plan_code', 'access_until'];
    public const REQUIRED = ['local_user_id', 'environment', 'past_due', 'reason', 'revision', 'changed_at'];

    /** Minimisation policy for a consumer of this event: every member, none of them personal beyond the opaque user id. */
    public const MINIMISATION = [
        'mode' => 'allowlist',
        'allow' => ['/local_user_id', '/environment', '/level', '/previous_level', '/past_due', '/reason', '/revision', '/changed_at',
            '/subscription_id', '/plan_code', '/access_until'],
        'mask' => [],
    ];

    /** @return array<string, string> JSON Pointer => what it must be; empty when valid */
    public static function errors(array $payload): array
    {
        $errors = [];

        foreach (self::REQUIRED as $member) {
            if (!array_key_exists($member, $payload)) {
                $errors["/$member"] = 'is required';
            }
        }

        foreach ($payload as $member => $value) {
            $reason = match ((string) $member) {
                'local_user_id' => UserId::valid($value) ? null : 'must be a positive user id as digits',
                'environment' => in_array($value, ['live', 'test'], true) ? null : 'must be live or test',
                'level', 'previous_level', 'plan_code' => is_string($value) && preg_match(PlanCatalog::CODE, $value) ? null : 'must be a lowercase code',
                'past_due' => is_bool($value) ? null : 'must be a boolean',
                'reason' => in_array($value, self::REASONS, true) ? null : 'must be one of ' . implode(', ', self::REASONS),
                'revision' => is_int($value) && $value >= 1 ? null : 'must be a positive integer',
                'changed_at', 'access_until' => is_string($value) && Timestamp::parse($value) !== null ? null : 'must be an RFC 3339 UTC time with milliseconds',
                'subscription_id' => is_string($value) && preg_match('/^[0-9a-f-]{36}$/D', $value) ? null : 'must be a subscription uuid',
                default => 'is not a member of ' . self::TYPE,
            };

            if ($reason !== null) {
                $errors['/' . $member] = $reason;
            }
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $payload null members are left out
     * @throws InvalidEventException
     */
    public static function event(array $payload, ?string $causationId = null): IntegrationEvent
    {
        $payload = array_filter($payload, static fn ($v) => $v !== null);
        $errors = self::errors($payload);

        if ($errors !== []) {
            throw new InvalidEventException(array_keys($errors), self::TYPE . ' breaks contract v' . self::VERSION . ': '
                . implode('; ', array_map(static fn ($p, $r) => "$p $r", array_keys($errors), $errors)) . '.');
        }

        $at = (string) $payload['changed_at'];

        return new IntegrationEvent(IntegrationEvent::newId(), self::TYPE, self::VERSION, Source::ID, self::ENTITY,
            $payload['environment'] . ':' . $payload['local_user_id'], null, $at, max($at, Timestamp::format(Carbon::now())),
            IntegrationEvent::newId(), $causationId === null ? null : substr($causationId, 0, 64), $payload);
    }
}
