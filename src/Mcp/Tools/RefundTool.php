<?php

namespace Elcreator\aFinaSubscriptions\Mcp\Tools;

use Elcreator\aFinaSubscriptions\Mcp\Tool;
use Elcreator\aFinaSubscriptions\Refunds\Refunds;
use Elcreator\aFinaSubscriptions\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('subscriptions.refund')]
#[Description('Destructive and irreversible. Refunds the last paid period of a subscription through aFina and ends the member\'s access at once, then asks the provider to cancel. Earlier periods are not touched. Never refunds twice: a repeat returns the same refund. Needs the subscriptions_refund and afina_refund permissions and the mcp:destructive scope; refused otherwise.')]
#[IsDestructive]
class RefundTool extends Tool implements DestructiveSite
{
    protected const PERMISSION = Permissions::REFUND;

    /** eMCP's per-call answer: destructive tools on and, for a token, the mcp:destructive scope. */
    public const CALL_PERMISSIONS = 'EvolutionCMS\eMCP\Support\CallPermissions';

    public function handle(Request $request): Response|ResponseFactory
    {
        $permissions = self::CALL_PERMISSIONS;

        // Fails closed: eMCP hides and refuses DestructiveSite tools, and this checks again for an eMCP that does not.
        if (!class_exists($permissions) || !$permissions::destructiveAllowed()) {
            return self::error('forbidden', 'Refunds need destructive tools enabled in eMCP and the mcp:destructive scope.', 403);
        }

        return parent::handle($request);
    }

    protected function run(array $args): array
    {
        return Container::getInstance()->make(Refunds::class)->endNow(self::string($args, 'subscription'), self::string($args, 'reason'), 'mcp')->toArray();
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subscription' => $schema->string()->required()->description('Subscription id (uuid)'),
            'reason' => $schema->string()->required()->description('Why the money goes back; kept with the refund'),
        ];
    }
}
