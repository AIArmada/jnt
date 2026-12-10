<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking;

use AIArmada\Jnt\Features\Tracking\Api\DeleteOrderTracking;
use AIArmada\Jnt\Features\Tracking\Api\ReadLatestTrackingScan;
use AIArmada\Jnt\Features\Tracking\Api\StoreTrackingEvents;
use AIArmada\Jnt\Features\Tracking\Api\TrackingPollCache;
use AIArmada\Jnt\Features\Tracking\Persistence\OrderTrackingCleanup;
use AIArmada\Jnt\Features\Tracking\Persistence\TrackingEventWriter;
use AIArmada\Jnt\Features\Tracking\Persistence\TrackingPollCacheStore;
use AIArmada\Jnt\Features\Tracking\Queries\LatestTrackingScan;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(StoreTrackingEvents::class, TrackingEventWriter::class);
        $app->bind(ReadLatestTrackingScan::class, LatestTrackingScan::class);
        $app->bind(DeleteOrderTracking::class, OrderTrackingCleanup::class);
        $app->bind(TrackingPollCache::class, TrackingPollCacheStore::class);
    }
}
