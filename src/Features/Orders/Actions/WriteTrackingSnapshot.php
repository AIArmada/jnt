<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Orders\Actions;

use AIArmada\CommerceSupport\Support\OwnerScopeConfigFactory;
use AIArmada\CommerceSupport\Support\OwnerWriteGuard;
use AIArmada\Jnt\Features\Orders\Api\UpdateTrackingSnapshot;
use AIArmada\Jnt\Features\Orders\Models\JntOrder;
use AIArmada\Jnt\Features\Tracking\Api\ReadLatestTrackingScan;
use DateTimeImmutable;
use RuntimeException;

final readonly class WriteTrackingSnapshot implements UpdateTrackingSnapshot
{
    public function handle(string $orderId, array $attributes, ?DateTimeImmutable $scanTime): void
    {
        $attributes = array_intersect_key($attributes, array_flip([
            'status', 'last_status_code', 'last_status', 'last_tracked_at',
            'problem_at', 'exception_at', 'returned_at', 'resolved_at', 'delivered_at',
        ]));

        (new JntOrder)->getConnection()->transaction(function () use ($orderId, $attributes, $scanTime): void {
            if (OwnerScopeConfigFactory::forModelClass(JntOrder::class)->enabled) {
                OwnerWriteGuard::findOrFailForOwner(JntOrder::class, $orderId);
            }

            $order = JntOrder::query()->lockForUpdate()->findOrFail($orderId);
            $latestStoredScan = app(ReadLatestTrackingScan::class)->forOrder($orderId, $order->owner_type, $order->owner_id);

            if ($scanTime === null || ($latestStoredScan !== null && $scanTime < $latestStoredScan) || $order->isCancelled()) {
                $attributes = array_intersect_key($attributes, ['last_tracked_at' => true]);
            }

            $order->fill($attributes);
            if (! $order->save()) {
                throw new RuntimeException('J&T tracking snapshot persistence was cancelled.');
            }
        });
    }
}
