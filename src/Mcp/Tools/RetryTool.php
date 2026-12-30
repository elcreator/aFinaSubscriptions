<?php

namespace Elcreator\aFinaSubscriptions\Mcp\Tools;

use Elcreator\aFinaSubscriptions\Mcp\DestructiveTool;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use EvolutionCMS\eMCP\Contracts\SpendsMoney;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('subscriptions.retry')]
#[Description('Destructive. Asks again, for one paid period, what its refund left undone: a refund that failed or was refused (a new attempt for what is due less what was refunded of the payment since, so never a second refund), and the provider cancel when it failed or was never asked. A refund that goes through ends the member\'s access at once, like subscriptions.refund. A confirmed refund or cancel is not asked again; an open one only with the same key or one lookup. Needs the subscriptions_refund and afina_refund permissions and the mcp:destructive scope, and mcp:spend where eMCP has it; refused otherwise.')]
#[IsDestructive]
class RetryTool extends DestructiveTool implements SpendsMoney
{
    protected function run(array $args): array
    {
        return Container::getInstance()->make(Refunds::class)->retry(self::string($args, 'subscription'), self::string($args, 'period'), 'mcp')->toArray();
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subscription' => $schema->string()->required()->description('Subscription id (uuid)'),
            'period' => $schema->string()->required()->description('Paid period id (uuid) from subscriptions.member; one period per call'),
        ];
    }
}
