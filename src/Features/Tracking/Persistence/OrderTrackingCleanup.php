<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking\Persistence;

use AIArmada\CommerceSupport\Features\Webhooks\Api\UnlinkWebhookOrder;
use AIArmada\Jnt\Features\Tracking\Api\DeleteOrderTracking;
use AIArmada\Jnt\Features\Tracking\Models\JntTrackingEvent;
use AIArmada\Jnt\Features\Tracking\Models\JntWebhookLog;

final readonly class OrderTrackingCleanup implements DeleteOrderTracking
{
    public function __construct(private UnlinkWebhookOrder $unlinkWebhookOrder) {}

    public function handle(string $orderId, ?string $ownerType, ?string $ownerId): void
    {
        JntTrackingEvent::query()->withoutOwnerScope()
            ->where('order_id', $orderId)->where('owner_type', $ownerType)->where('owner_id', $ownerId)->delete();

        $this->unlinkWebhookOrder->handle(JntWebhookLog::WEBHOOK_NAME, $orderId, $ownerType, $ownerId);
    }
}
