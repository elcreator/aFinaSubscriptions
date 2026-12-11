<?php

namespace Elcreator\aFinaSubscriptions\Subscriptions;

/** @internal The subscription was erased between its read and its lock: rolls back the state transaction. */
final class ErasedMeanwhile extends \RuntimeException
{
}
