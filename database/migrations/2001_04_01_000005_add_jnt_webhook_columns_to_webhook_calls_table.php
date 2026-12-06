<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! config('jnt.webhooks.enabled', true)) {
            return;
        }

        if (! Schema::hasTable('webhook_calls')) {
            return;
        }

        Schema::table('webhook_calls', function (Blueprint $table): void {
            $table->foreignUuid('order_id')->nullable()->index();

            $table->string('tracking_number', 30)->nullable()->index();

            $table->string('order_reference', 50)->nullable()->index();

            $table->string('digest', 255)->nullable();

            $table->string('processing_status', 32)->default('pending')->index();

            $table->text('processing_error')->nullable();

            $table->index(['processing_status', 'created_at'], 'jnt_webhook_calls_pending_idx');
        });
    }
};
