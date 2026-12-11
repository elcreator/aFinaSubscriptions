<?php

namespace Elcreator\aFinaSubscriptions\Mcp\Tools;

use Elcreator\aFinaSubscriptions\Admin\Reads;
use Elcreator\aFinaSubscriptions\Mcp\Tool;
use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('subscriptions.health')]
#[Description('Read-only. Subscriptions at risk: counts per status; past_due (a renewal failed, the provider still retries) and grace (the provider gave up, access lasts until grace_until), with grace_until; expiring: canceled subscriptions whose access ends within `days` (default 7). Also confirmations of the withdrawal consent not delivered yet, mails that failed, refunds still open and subject erasures waiting for a subscription to stop billing (erasure_requests) and staff free-text reasons an erasure marked for review (reason_reviews: count and row ids, not the text). Members appear by user id and a masked e-mail.')]
#[IsReadOnly]
class HealthTool extends Tool
{
    protected function run(array $args): array
    {
        $environment = self::string($args, 'environment');

        return Container::getInstance()->make(Reads::class)->health(isset($args['days']) && is_numeric($args['days']) ? (int) $args['days'] : Reads::EXPIRING_DAYS,
            in_array($environment, ['live', 'test'], true) ? $environment : null);
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->min(1)->max(90)->description('Access ending within this many days counts as expiring (default 7)'),
            'environment' => $schema->string()->enum(['live', 'test'])->description('Only this environment'),
        ];
    }
}
