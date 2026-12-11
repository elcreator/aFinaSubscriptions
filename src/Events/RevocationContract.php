<?php

namespace Elcreator\aFinaSubscriptions\Events;

use Carbon\Carbon;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\InvalidEventException;
use Elcreator\aFina\Events\Timestamp;

/**
 * Contract v1 of `AllowanceRevoked`: after a refund of a paid period a manager takes back part of its allowance.
 * Envelope: schema 1, entity type `subscription` (id: the subscription uuid), so it follows the `AllowanceGranted` it
 * reduces. Payload:
 *
 * - `allowance_id` the granted allowance (`afsub:<period uuid>:<kind>`), `environment`, `local_user_id`, `allowance`
 *   (the kind), `period_start`, `period_end` as in AllowanceGranted;
 * - `revoke` (1 to 1000) the units the manager decided to take back, `proposed` (0 to 1000) what the package proposed;
 * - `actor` who decided, `reason` (optional, at most 255 characters), `revision` from 1 per allowance_id: each event
 *   takes back `revoke` more, never twice for one revision;
 * - optional `subscription_id` and `refund_id` (the aFina refund).
 *
 * The package does not know what was used: the consumer takes back at most what is still unused.
 */
final class RevocationContract
{
    public const TYPE = 'AllowanceRevoked';
    public const VERSION = 1;
    public const ENTITY = 'subscription';

    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D';
    private const MEMBERS = ['allowance_id', 'environment', 'local_user_id', 'allowance', 'period_start', 'period_end', 'revoke', 'proposed', 'actor',
        'reason', 'revision', 'subscription_id', 'refund_id'];

    /** @return array<string, string> */
    public static function errors(array $payload): array
    {
        $errors = [];
        $string = static fn (mixed $v, int $max): bool => is_string($v) && $v !== '' && strlen($v) <= $max;

        if (!$string($payload['allowance_id'] ?? null, 128)) {
            $errors['/allowance_id'] = 'must be a string of 1-128 characters';
        }

        if (!in_array($payload['environment'] ?? null, ['live', 'test'], true)) {
            $errors['/environment'] = 'must be live or test';
        }

        if (!UserId::valid($payload['local_user_id'] ?? null)) {
            $errors['/local_user_id'] = 'must be a positive user id as a string of digits';
        }

        if (!is_string($payload['allowance'] ?? null) || !preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $payload['allowance'])) {
            $errors['/allowance'] = 'must be a lowercase kind such as downloads';
        }

        foreach (['period_start', 'period_end'] as $member) {
            if (!is_string($payload[$member] ?? null) || !preg_match(self::TIME, $payload[$member])) {
                $errors["/$member"] = 'must be an RFC 3339 time with an offset';
            }
        }

        foreach (['revoke' => 1, 'proposed' => 0] as $member => $min) {
            $value = $payload[$member] ?? null;

            if (!is_int($value) || $value < $min || $value > AllowanceContract::MAX_QUANTITY) {
                $errors["/$member"] = "must be an integer from $min to " . AllowanceContract::MAX_QUANTITY;
            }
        }

        if (!$string($payload['actor'] ?? null, 64)) {
            $errors['/actor'] = 'must be a string of 1-64 characters';
        }

        if (array_key_exists('reason', $payload) && (!is_string($payload['reason']) || mb_strlen($payload['reason']) > 255)) {
            $errors['/reason'] = 'must be a string of at most 255 characters';
        }

        if (!is_int($payload['revision'] ?? null) || $payload['revision'] < 1) {
            $errors['/revision'] = 'must be a positive integer';
        }

        foreach (['subscription_id', 'refund_id'] as $member) {
            if (array_key_exists($member, $payload) && !$string($payload[$member], 191)) {
                $errors["/$member"] = 'must be a string of 1-191 characters';
            }
        }

        foreach (array_keys($payload) as $member) {
            if (!in_array($member, self::MEMBERS, true)) {
                $errors['/' . $member] = 'is not a member of ' . self::TYPE;
            }
        }

        return $errors;
    }

    /** @throws InvalidEventException */
    public static function event(array $payload, string $subscriptionUuid, string $connectionId, string $occurredAt, ?string $causationId = null): IntegrationEvent
    {
        $payload = array_filter($payload, static fn ($v) => $v !== null);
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
