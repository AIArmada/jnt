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

        $table = (string) config('jnt.database.tables.webhook_calls', 'webhook_calls');

        if (! Schema::hasTable($table)) {
            return;
        }

        Schema::table($table, function (Blueprint $table): void {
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
