<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

/** A row changed between its read and its write; the caller retries from a fresh read. */
final class ConcurrentChange extends \RuntimeException
{
}
