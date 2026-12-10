<?php

declare(strict_types=1);

namespace AIArmada\Jnt\Features\Waybills;

use AIArmada\Jnt\Features\Waybills\Actions\IssuePrintableWaybill;
use AIArmada\Jnt\Features\Waybills\Api\PrintableWaybill;
use Illuminate\Support\ServiceProvider;

final class FeatureServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $app = $this->app;

        $app->bind(PrintableWaybill::class, IssuePrintableWaybill::class);
    }
}
