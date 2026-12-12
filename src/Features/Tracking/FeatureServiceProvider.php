<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Tracking;

use AIArmada\Jnt\Contracts\StatusMappingStrategyInterface;
use AIArmada\Jnt\Contracts\TrackingReader;
use AIArmada\Jnt\Features\Tracking\Actions\JntTrackingService;
use AIArmada\Jnt\Features\Tracking\Api\DeleteOrderTracking;
use AIArmada\Jnt\Features\Tracking\Api\ReadLatestTrackingScan;
use AIArmada\Jnt\Features\Tracking\Api\ReadTrackingStatus;
use AIArmada\Jnt\Features\Tracking\Api\StoreTrackingEvents;
use AIArmada\Jnt\Features\Tracking\Api\TrackingPollCache;
use AIArmada\Jnt\Features\Tracking\Persistence\OrderTrackingCleanup;
use AIArmada\Jnt\Features\Tracking\Persistence\TrackingEventWriter;
use AIArmada\Jnt\Features\Tracking\Persistence\TrackingPollCacheStore;
use AIArmada\Jnt\Features\Tracking\Queries\LatestTrackingScan;
use AIArmada\Jnt\Features\Tracking\Support\JntStatusMapper;
use AIArmada\Jnt\Features\Tracking\Support\WebhookService;
use AIArmada\Jnt\Services\JntExpressService;
use AIArmada\Jnt\Support\StatusMappingStrategyRegistry;
use Illuminate\Contracts\Foundation\Application;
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

        $app->bind(WebhookService::class, fn (Application $app): WebhookService => new WebhookService(
            privateKey: $app->make('config')->get('jnt.private_key'),
        ));

        $app->singleton(JntStatusMapper::class, fn (): JntStatusMapper => new JntStatusMapper);
        $app->alias(JntStatusMapper::class, 'jnt.status-mapper');
        $app->bind(StatusMappingStrategyInterface::class, fn (Application $app): StatusMappingStrategyInterface => $app->make(JntStatusMapper::class));

        $app->singleton(StatusMappingStrategyRegistry::class, function (): StatusMappingStrategyRegistry {
            $registry = new StatusMappingStrategyRegistry;

            $registry->register(app(JntStatusMapper::class));

            return $registry;
        });

        $app->bind(JntTrackingService::class, fn (Application $app): JntTrackingService => new JntTrackingService(
            expressService: $app->make(JntExpressService::class),
            statusMapper: $app->make(JntStatusMapper::class),
        ));
        $app->alias(JntTrackingService::class, 'jnt.tracking');
        $app->bind(ReadTrackingStatus::class, fn (Application $app): ReadTrackingStatus => $app->make(JntTrackingService::class));
        $app->bind(TrackingReader::class, fn (Application $app): TrackingReader => $app->make(JntTrackingService::class));
    }
}
