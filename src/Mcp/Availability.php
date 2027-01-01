<?php

namespace Elcreator\aFinaSubscriptions\Mcp;

/** Whether the site has an eMCP the tools can use. Kept apart from ToolProvider, which PHP cannot even load without eMCP. */
final class Availability
{
    /** The eMCP contracts the tools implement; without any of them the tools are not offered at all. */
    public const CONTRACTS = [
        'EvolutionCMS\eMCP\Contracts\ToolProvider',
        'EvolutionCMS\eMCP\Contracts\RequiresPermission',
        'EvolutionCMS\eMCP\Contracts\WritesSite',
        'EvolutionCMS\eMCP\Contracts\DestructiveSite',
    ];

    public const REGISTRY = 'EvolutionCMS\eMCP\Services\ToolRegistry';

    public static function available(): bool
    {
        foreach (self::CONTRACTS as $contract) {
            if (!interface_exists($contract)) {
                return false;
            }
        }

        return class_exists(self::REGISTRY) && class_exists('Laravel\Mcp\Server\Tool');
    }
}
