<?php

namespace Elcreator\aFinaSubscriptions\SCommerce;

use Elcreator\aFina\Commerce\ElectronicReason;
use Elcreator\aFina\Commerce\ElectronicReasons;
use Elcreator\aFina\Commerce\OrderLine;
use Elcreator\aFinaSubscriptions\Plans\Plan;
use Elcreator\aFinaSubscriptions\Plans\PlanCatalog;
use Illuminate\Contracts\Container\Container;

/**
 * Tells aFina which order lines are access for a paid period: plan products bought through the cart, and period
 * orders written before the reason was stored on their line. Nothing happens with an aFina without ElectronicReasons.
 */
final class ElectronicPlans
{
    /** Starts the line key of a period order; the plan code follows. */
    public const LINE_PREFIX = 'afsub:';

    public static function declare(Container $app, string $package): void
    {
        if (class_exists(ElectronicReasons::class)) {
            // The plans are read when a line is asked about: an invalid plan config must not stop the boot.
            $app->make(ElectronicReasons::class)->declare($package, static fn (OrderLine $line): ?string => self::covers($line, $app->make(PlanCatalog::class))
                ? ElectronicReason::SUBSCRIPTION : null);
        }
    }

    /** A line that several plans share is electronic only when all of them are. */
    private static function covers(OrderLine $line, PlanCatalog $catalog): bool
    {
        if (str_starts_with($line->lineKey, self::LINE_PREFIX)) {
            return $catalog->get(substr($line->lineKey, strlen(self::LINE_PREFIX)))?->electronic ?? false;
        }

        $sameProduct = static fn (Plan $plan): bool => $plan->productId > 0 && $plan->productId === $line->productId;
        // The SKU tells the plans of one product apart; it never claims another product than the plan names.
        $plans = array_filter($catalog->all(), static fn (Plan $plan): bool => in_array($plan->sku, [$line->sku, $line->productSku], true)
            && ($plan->productId === 0 || $sameProduct($plan)));
        $plans = $plans ?: array_filter($catalog->all(), $sameProduct);

        return $plans !== [] && array_filter($plans, static fn (Plan $plan): bool => !$plan->electronic) === [];
    }
}
