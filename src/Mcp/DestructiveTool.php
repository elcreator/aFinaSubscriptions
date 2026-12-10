<?php

namespace Elcreator\aFinaSubscriptions\Mcp;

use Elcreator\aFinaSubscriptions\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;

/** A tool that moves money: the refund permission, then both refund keys in Refunds, and eMCP's destructive scope. */
abstract class DestructiveTool extends Tool implements DestructiveSite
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
}
