<?php

namespace Elcreator\aFinaSubscriptions\Privacy;

use Elcreator\aFina\Privacy\SharedSubject;

/**
 * aFinaSubscriptions' answer to `evo.SubjectData {action, subject: {email, user_id, external_ids}, dry_run}`, which
 * aFina's `afina:subject:*` commands fire: the subject's rows by user id, as
 * `{package, locations, found, needs_review?, exported?, erased?}`, or null when there are none. The package stores no
 * email and no provider customer id, so a subject named without a user id is not found here. Export and erase are
 * answered only while the owner switched on aFina's `privacy.shared_subject`.
 */
final class SubjectListener
{
    public const EVENT = 'evo.SubjectData';
    public const PACKAGE = 'aFinaSubscriptions';

    /** @param \Closure(): SubjectData $data */
    public function __construct(private \Closure $data)
    {
    }

    /** @return array<string, mixed>|null */
    public function __invoke(mixed $payload = null): ?array
    {
        $action = is_array($payload) ? ($payload['action'] ?? null) : null;
        $subject = is_array($payload) && is_array($payload['subject'] ?? null) ? $payload['subject'] : [];
        $userId = SubjectData::userId($subject['user_id'] ?? null);

        if (!in_array($action, ['find', 'export', 'erase'], true) || $userId === null || ($action !== 'find' && !SharedSubject::enabled())) {
            return null;
        }

        $data = ($this->data)();
        $found = $data->find($userId);
        // Anything but an explicit false is a dry run: an erase never happens by omission.
        $dryRun = ($payload['dry_run'] ?? true) !== false;

        if ($found === []) {
            // An erasure that failed after it unlinked the rows is finished by repeating it, with an actor and a reason as that one.
            if ($action === 'erase' && !$dryRun && self::filled($payload['actor'] ?? null) && self::filled($payload['reason'] ?? null)) {
                $data->forgetMails($userId);
            }

            return null;
        }

        $answer = ['package' => self::PACKAGE, 'locations' => array_keys($found), 'found' => array_sum($found)];

        if (($review = $data->review($userId)) !== []) {
            $answer['needs_review'] = $review;
        }

        if ($action === 'export' && !$dryRun) {
            $answer['exported'] = $data->export($userId);
        }

        if ($action === 'erase' && !$dryRun) {
            $erasureId = $payload['erasure_id'] ?? null;
            // Without an actor and a reason this throws; aFina then lists the package as failed.
            $result = $data->erase($userId, is_string($payload['actor'] ?? null) ? $payload['actor'] : '',
                is_string($payload['reason'] ?? null) ? $payload['reason'] : '', is_scalar($erasureId) ? (string) $erasureId : null);
            $answer['erased'] = $result['erased'];
            unset($answer['needs_review']);

            if ($result['needs_review'] !== []) {
                $answer['needs_review'] = $result['needs_review'];
            }
        }

        return $answer;
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}
