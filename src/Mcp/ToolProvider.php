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
