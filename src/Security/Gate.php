<?php

namespace Elcreator\aFinaSubscriptions\Security;

/**
 * The manager the current call runs as, and what they may do: the manager session, or the token owner eMCP set up a
 * session for. Without a signed-in manager nothing is allowed.
 */
final class Gate
{
    /** @var \Closure(string): bool */
    private \Closure $permitted;

    /** @var \Closure(): int */
    private \Closure $user;

    /**
     * @param (\Closure(string): bool)|null $permitted
     * @param (\Closure(): int)|null $user
     */
    public function __construct(?\Closure $permitted = null, ?\Closure $user = null)
    {
        $this->user = $user ?? static fn (): int => (int) evo()->getLoginUserID('mgr');
        $this->permitted = $permitted ?? static fn (string $permission): bool => (bool) evo()->hasPermission($permission, 'mgr');
    }

    public function userId(): int
    {
        return ($this->user)();
    }

    public function can(string $permission): bool
    {
        return $this->userId() > 0 && ($this->permitted)($permission);
    }

    /** Both the package's and the kernel's refund keys: only then is a refund button shown. */
    public function canRefund(): bool
    {
        return $this->can(Permissions::REFUND) && $this->can(Permissions::KERNEL_REFUND);
    }

    /** @throws Forbidden */
    public function require(string $permission): void
    {
        if (!$this->can($permission)) {
            throw new Forbidden($permission);
        }
    }

    /**
     * Both refund keys, before any refund action: one that sends nothing to the kernel (covered, already confirmed)
     * still ends access and billing.
     *
     * @throws Forbidden
     */
    public function requireRefund(): void
    {
        $this->require(Permissions::REFUND);
        $this->require(Permissions::KERNEL_REFUND);
    }

    /** @param string $channel manager or mcp */
    public function actorId(string $channel): string
    {
        return $channel . ':' . $this->userId();
    }
}
