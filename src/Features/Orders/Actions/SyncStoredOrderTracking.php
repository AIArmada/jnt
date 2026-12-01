<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Orders\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Jnt\Features\Orders\Api\SyncStoredTracking;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use DomainException;

final class SyncStoredOrderTracking implements SyncStoredTracking
{
    public function execute(string $orderId): void
    {
        $order = OwnerScopeConfigFactory::fromConfig('jnt.owner')->enabled
            ? OwnerWriteGuard::findOrFailForOwner(JntOrder::class, $orderId)
            : JntOrder::query()->findOrFail($orderId);

        if ($order->tracking_number === null || $order->tracking_number === '') {
            throw new DomainException('The order has no tracking number.');
        }

        app(SyncOrderTracking::class)->syncOrderTracking($order);
    }
}
