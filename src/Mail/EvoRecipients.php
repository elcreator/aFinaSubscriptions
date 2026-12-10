<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/** The e-mail of the EVO web user (`user_attributes.email`); the same in both environments. */
final class EvoRecipients implements Recipients
{
    public const MODEL = 'EvolutionCMS\Models\UserAttribute';

    public function email(string $environment, string $userId): ?string
    {
        $model = self::MODEL;

        if (!ctype_digit($userId) || !class_exists($model)) {
            return null;
        }

        $email = $model::query()->where('internalKey', (int) $userId)->value('email');

        return is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }
}
