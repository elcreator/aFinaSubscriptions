<?php

namespace Elcreator\aFinaSubscriptions\Support;

/** The site's clock, asked only whether a deadline has passed; billing and legal dates come from the facts. */
interface Clock
{
    /** Now as an RFC 3339 UTC time with milliseconds. */
    public function now(): string;
}
