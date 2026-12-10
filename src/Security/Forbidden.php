<?php

namespace Elcreator\aFinaSubscriptions\Security;

/** The current manager lacks a permission. */
final class Forbidden extends \RuntimeException
{
    public function __construct(public readonly string $permission)
    {
        parent::__construct('The manager lacks the permission ' . $permission . '.');
    }
}
