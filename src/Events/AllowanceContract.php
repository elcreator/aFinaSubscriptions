<?php

namespace Elcreator\aFinaSubscriptions\Events;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Timestamp;

/**
 * Contract v1 of `AllowanceGranted`, as its consumer aPaywall (W02) reads it: a paid period comes with an
 * allowance such as download credits. Envelope: schema 1, entity type `subscription` (id: this package's
 * subscription uuid). Payload:
 *
 * - `allowance_id` 1 to 128 characters: `afsub:<period uuid>:<kind>`; a repeat adds nothing;
 * - `environment`, `local_user_id` (digits), `allowance` (the kind), `quantity` (1 to 1000);
 * - `period_start`, `period_end` RFC 3339 with an offset, the end after the start; unused units lapse at the end;
 * - optional `subscription_id` (the subscription uuid) and `plan_ref` (the plan code).
 */
final class AllowanceContract
{
    public const TYPE = 'AllowanceGranted';
    public const VERSION = 1;
    public const ENTITY = 'subscription';
    public const MAX_QUANTITY = 1000;

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D';

    public static function allowanceId(string $periodUuid, string $kind): string
    {
        return 'afsub:' . $periodUuid . ':' . $kind;
    }

    /** @return array<string, string> */
    public static function errors(array $payload): array
    {
        $errors = [];
        $id = $payload['allowance_id'] ?? null;

        if (!is_string($id) || $id === '' || strlen($id) > 128) {
            $errors['/allowance_id'] = 'must be a string of 1-128 characters';
        }

        if (!in_array($payload['environment'] ?? null, ['live', 'test'], true)) {
            $errors['/environment'] = 'must be live or test';
        }

        $user = $payload['local_user_id'] ?? null;

        if (!is_string($user) || !ctype_digit($user) || (int) $user <= 0 || strlen($user) > 10) {
            $errors['/local_user_id'] = 'must be a positive user id as a string of digits';
        }

        if (!is_string($payload['allowance'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $payload['allowance'])) {
            $errors['/allowance'] = 'must be a lowercase kind such as downloads';
        }

        $quantity = $payload['quantity'] ?? null;

        if (!is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY) {
            $errors['/quantity'] = 'must be an integer from 1 to ' . self::MAX_QUANTITY;
        }

        $start = $payload['period_start'] ?? null;
        $end = $payload['period_end'] ?? null;

        if (!is_string($start) || !preg_match(self::TIME, $start)) {
            $errors['/period_start'] = 'must be an RFC 3339 time with an offset';
        }

        if (!is_string($end) || !preg_match(self::TIME, $end)) {
            $errors['/period_end'] = 'must be an RFC 3339 time with an offset';
        } elseif (!isset($errors['/period_start']) && new \DateTimeImmutable($end) <= new \DateTimeImmutable($start)) {
            $errors['/period_end'] = 'must be after period_start';
        }

        foreach (['subscription_id', 'plan_ref'] as $member) {
            if (array_key_exists($member, $payload) && (!is_string($payload[$member]) || $payload[$member] === '' || strlen($payload[$member]) > 191)) {
                $errors["/$member"] = 'must be a string of 1-191 characters';
            }
        }

        foreach (array_keys($payload) as $member) {
            if (!in_array($member, ['allowance_id', 'environment', 'local_user_id', 'allowance', 'quantity', 'period_start', 'period_end',
                'subscription_id', 'plan_ref'], true)) {
                $errors['/' . $member] = 'is not a member of ' . self::TYPE;
            }
        }

        return $errors;
    }

    /** @throws InvalidEventException */
    public static function event(array $payload, string $subscriptionUuid, string $connectionId, string $occurredAt, ?string $causationId = null): IntegrationEvent
    {
        $errors = self::errors($payload);

        if ($errors !== []) {
            throw new InvalidEventException(array_keys($errors), self::TYPE . ' breaks contract v' . self::VERSION . ': '
                . implode('; ', array_map(static fn ($p, $r) => "$p $r", array_keys($errors), $errors)) . '.');
        }

        return new IntegrationEvent(IntegrationEvent::newId(), self::TYPE, self::VERSION, Source::ID, self::ENTITY, $subscriptionUuid,
            $connectionId, $occurredAt, max($occurredAt, Timestamp::format(Carbon::now())), IntegrationEvent::newId(),
            $causationId === null ? null : substr($causationId, 0, 64), $payload);
    }
}
