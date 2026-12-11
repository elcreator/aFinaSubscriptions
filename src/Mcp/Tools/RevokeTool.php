<?php

namespace Elcreator\aFinaSubscriptions\Mcp\Tools;

use Elcreator\aFinaSubscriptions\Mcp\DestructiveTool;
use Elcreator\aFinaSubscriptions\Refunds\Revocations;
use Elcreator\aFinaSubscriptions\Support\Clock;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('subscriptions.revoke')]
#[Description('Destructive. Decides how many credits a confirmed refund takes back from the member\'s allowance: a decision waiting on the member page (subscriptions.member: revocations with status awaiting). 0 takes nothing back. Once per decision. Needs the subscriptions_refund and afina_refund permissions and the mcp:destructive scope.')]
#[IsDestructive]
class RevokeTool extends DestructiveTool
{
    protected function run(array $args): array
    {
        $app = Container::getInstance();
        $gate = self::gate();
        $gate->requireRefund();
        $units = filter_var($args['revoke'] ?? null, FILTER_VALIDATE_INT);
        $row = $app->make(Revocations::class)->decide(self::string($args, 'revocation'), $units === false ? -1 : $units, $gate->actorId('mcp'),
            self::string($args, 'reason'), $app->make(Clock::class)->now());

        return ['revocation' => (string) $row->uuid, 'kind' => (string) $row->kind, 'revoke' => (int) $row->revoke, 'revision' => $row->revision === null ? null : (int) $row->revision];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'revocation' => $schema->string()->required()->description('Id of the waiting credits decision'),
            'revoke' => $schema->integer()->required()->min(0)->max(1000)->description('Credits to take back; 0 for none'),
            'reason' => $schema->string()->description('Why; sent to the allowance consumer'),
        ];
    }
}
