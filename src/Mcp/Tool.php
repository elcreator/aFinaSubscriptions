<?php

namespace Elcreator\aFinaSubscriptions\Mcp;

use Elcreator\aFinaSubscriptions\Security\Forbidden;
use Elcreator\aFinaSubscriptions\Security\Gate;
use Elcreator\aFinaSubscriptions\Security\Permissions;
use Elcreator\aFinaSubscriptions\Subscriptions\SubscriptionRefused;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use EvolutionCMS\eMCP\Support\ToolError;
use Illuminate\Container\Container;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool as McpTool;

/**
 * A subscriptions MCP tool. eMCP runs the call as the token owner's manager session, so the package's Gate sees that
 * manager; RequiresPermission is eMCP's entry gate and the tool checks the same key again. A refusal is a ToolError
 * result with a code the agent can branch on.
 */
abstract class Tool extends McpTool implements RequiresPermission
{
    protected const PERMISSION = Permissions::VIEW;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    abstract protected function run(array $args): array;

    public function handle(Request $request): Response|ResponseFactory
    {
        try {
            self::gate()->require(static::PERMISSION);

            return Response::structured($this->run($request->all()));
        } catch (Forbidden $e) {
            return self::error('forbidden', $e->getMessage(), 403);
        } catch (SubscriptionRefused $e) {
            $message = (string) Container::getInstance()->make('translator')->get($e->messageKey());

            return self::error('refused', $message, 422, array_filter(['refusal' => $e->refusal, 'code' => $e->providerCode]));
        }
    }

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    protected static function gate(): Gate
    {
        return Container::getInstance()->make(Gate::class);
    }

    /** @param array<string, mixed> $extra */
    protected static function error(string $code, string $message, int $status, array $extra = []): Response
    {
        $payload = ['ok' => false, 'error' => $code, 'message' => $message, 'status' => $status] + $extra;

        // An eMCP without ToolError gets the same JSON object.
        return class_exists(ToolError::class)
            ? ToolError::make($code, $message, $status, $extra)
            : Response::error((string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** @param array<string, mixed> $args */
    protected static function string(array $args, string $key): string
    {
        return isset($args[$key]) && is_scalar($args[$key]) ? trim((string) $args[$key]) : '';
    }
}
