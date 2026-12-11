<?php

namespace Elcreator\aFinaSubscriptions\Mcp\Tools;

use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\Mcp\Tool;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('subscriptions.member')]
#[Description('Read-only. One subscription, by its id or by the member\'s user id (the newest one): status, plan, level, period, grace, its paid periods with their orders and refunds, mails sent, the withdrawal window, credits decisions after refunds (revocations; awaiting ones wait for subscriptions.revoke) with the proposal for a refund now (revoke_preview), and the history (opened, paid, status and plan changes, failed attempts, refunds). The e-mail is masked; no provider customer data.')]
#[IsReadOnly]
class MemberTool extends Tool
{
    protected function run(array $args): array
    {
        $reads = Container::getInstance()->make(Reads::class);
        $id = self::string($args, 'subscription');

        if ($id === '' && ctype_digit(self::string($args, 'user'))) {
            $environment = self::string($args, 'environment');
            $id = (string) ($reads->subscribers(['user' => self::string($args, 'user'), 'environment' => $environment === '' ? 'live' : $environment])['rows'][0]['id'] ?? '');
        }

        return ['subscription' => ($id === '' ? null : $reads->member($id)) ?? throw new SubscriptionRefused('not_found')];
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'subscription' => $schema->string()->description('Subscription id (uuid)'),
            'user' => $schema->string()->description('Or the member\'s web user id: their newest subscription'),
            'environment' => $schema->string()->enum(['live', 'test'])->description('With user: the environment (default live)'),
        ];
    }
}
