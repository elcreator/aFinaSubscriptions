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
#[Description('Read-only. Subscriptions at risk: counts per status; past_due (a renewal failed, the provider still retries) and grace (the provider gave up, access lasts until grace_until), with grace_until; expiring: canceled subscriptions whose access ends within `days` (default 7). Also confirmations of the withdrawal consent not delivered yet, mails that failed, refunds still open and subject erasures waiting for a subscription to stop billing (erasure_requests) and staff free-text reasons an erasure marked for review (reason_reviews: count, page, pages and row ids, not the text; 50 a page, `reasons_page` picks the page). payer_addresses: whether aFina requires the payer address at the opening, and how many of the newest 20 subscriptions were opened without a complete one, with the missing fields; null when this aFina has no such rule. withdrawal_holidays: what is missing to extend withdrawal periods by public holidays: seller_country (null: not set), missing_lists (countries without a list), unknown_buyers and invalid config entries; null when the site sells under the content waiver only. Members appear by user id and a masked e-mail.')]
#[IsReadOnly]
class HealthTool extends Tool
{
    protected function run(array $args): array
    {
        $environment = self::string($args, 'environment');

        return Container::getInstance()->make(Reads::class)->health(isset($args['days']) && is_numeric($args['days']) ? (int) $args['days'] : Reads::EXPIRING_DAYS,
            in_array($environment, ['live', 'test'], true) ? $environment : null, isset($args['reasons_page']) && is_numeric($args['reasons_page']) ? (int) $args['reasons_page'] : 1);
    }

    /** @return array<string, JsonSchema> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'days' => $schema->integer()->min(1)->max(90)->description('Access ending within this many days counts as expiring (default 7)'),
            'reasons_page' => $schema->integer()->min(1)->description('Page of reason_reviews (default 1)'),
            'environment' => $schema->string()->enum(['live', 'test'])->description('Only this environment'),
        ];
    }
}
