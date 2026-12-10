<?php

namespace Elcreator\aFinaSubscriptions\Security;

use Elcreator\aFina\Security\Permissions as Kernel;

/**
 * EVO manager permissions of the package. Viewing shows plans, subscribers, their history, payments and mails;
 * refund is its own key. A refund also needs the kernel's `afina_refund`, which aFina never grants to a role by itself.
 */
final class Permissions
{
    public const GROUP = 'aFinaSubscriptions';

    public const VIEW = 'subscriptions_view';
    public const MANAGE = 'subscriptions_manage';
    public const REFUND = 'subscriptions_refund';

    /** The kernel key PaymentRefunder checks for every refund. */
    public const KERNEL_REFUND = Kernel::REFUND;
    public const KERNEL_VIEW = Kernel::VIEW;

    /** @var array<string, array{name: string, lang_key: string}> */
    public const ALL = [
        self::VIEW => ['name' => 'View subscriptions', 'lang_key' => 'aFinaSubscriptions::global.permission_view'],
        self::MANAGE => ['name' => 'Manage subscriptions', 'lang_key' => 'aFinaSubscriptions::global.permission_manage'],
        self::REFUND => ['name' => 'Refund subscription periods', 'lang_key' => 'aFinaSubscriptions::global.permission_refund'],
    ];

    /** What the Administrator role (id 1) gets on install. */
    public const ADMINISTRATOR_DEFAULTS = [self::VIEW, self::MANAGE, self::REFUND];

    /** The role that follows members: subscribers, aFina payments and deliveries, and no refunds. */
    public const MEMBERSHIP_MANAGER_ROLE = 'Membership manager';
    public const MEMBERSHIP_MANAGER = [self::VIEW, self::KERNEL_VIEW];
}
