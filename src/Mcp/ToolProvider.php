<?php

namespace Elcreator\aFinaSubscriptions\Mcp;

use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;
use Illuminate\Container\Container;

/**
 * Offers subscriptions to AI agents through eMCP (evolution-cms/emcp), a soft dependency: the service provider
 * registers this class only when eMCP and its permission and destructive markers exist, so nothing under Mcp loads
 * on a site without it.
 */
final class ToolProvider implements Contract
{
    public const TOOLS = [Tools\HealthTool::class, Tools\MemberTool::class, Tools\RefundTool::class, Tools\RetryTool::class, Tools\RevokeTool::class];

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

    public function server(): string
    {
        $app = Container::getInstance();

        return $app->bound('config') ? (string) $app['config']->get('cms.settings.aFinaSubscriptions.mcp.server', 'content') : 'content';
    }

    public function tools(): array
    {
        return self::TOOLS;
    }
}
