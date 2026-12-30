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

#[Name('subscriptions.refund')]
#[Description('Destructive and irreversible. Refunds the last paid period of a subscription through aFina and ends the member\'s access at once, then asks the provider to cancel. Earlier periods are not touched. Never refunds twice: a repeat returns the same refund. Needs the subscriptions_refund and afina_refund permissions and the mcp:destructive scope, and mcp:spend where eMCP has it; refused otherwise.')]
#[IsDestructive]
class RefundTool extends DestructiveTool implements SpendsMoney
{
    protected function run(array $args): array
    {
        $revoke = isset($args['revoke']) && is_array($args['revoke']) ? $args['revoke'] : null;

        return Container::getInstance()->make(Refunds::class)->endNow(self::string($args, 'subscription'), self::string($args, 'reason'), 'mcp', $revoke)->toArray();
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subscription' => $schema->string()->required()->description('Subscription id (uuid)'),
            'reason' => $schema->string()->required()->description('Why the money goes back; kept with the refund'),
            'revoke' => $schema->object()->description('Credits to take back per allowance kind once the refund is confirmed, e.g. {"downloads": 1}; a kind left out takes the proposal (subscriptions.member: revoke_preview). Omitted: the refund waits for a credits decision (subscriptions.revoke)'),
        ];
    }
}
