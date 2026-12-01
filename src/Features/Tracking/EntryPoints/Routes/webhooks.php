<?php

declare(strict_types=1);

use AIArmada\Jnt\Features\Tracking\EntryPoints\Http\WebhookController;
use Illuminate\Support\Facades\Route;

if ((bool) config('jnt.webhooks.enabled', true)) {
    Route::post(
        config('jnt.webhooks.route', 'webhooks/jnt/status'),
        [WebhookController::class, 'handle']
    )
        ->name('jnt.webhooks.status')
        ->middleware(config('jnt.webhooks.middleware', ['api']));
}
