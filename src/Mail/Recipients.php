<?php

namespace Elcreator\aFinaSubscriptions\Mail;

/** Where to write to a member. */
interface Recipients
{
    /** The member's e-mail address, or null when there is none. */
    public function email(string $environment, string $userId): ?string;
}
