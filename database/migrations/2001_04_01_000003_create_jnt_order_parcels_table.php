<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tables = config('jnt.database.tables', []);
        $prefix = config('jnt.database.table_prefix', 'jnt_');
        $orderParcelsTable = $tables['order_parcels'] ?? $prefix . 'order_parcels';
        Schema::create($orderParcelsTable, function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('order_id')->index();
            $table->unsignedInteger('sequence')->default(0)->index();
            $table->string('tracking_number', 30);
            $table->decimal('actual_weight', 10, 3)->nullable();
            $table->decimal('length', 8, 2)->nullable();
            $table->decimal('width', 8, 2)->nullable();
            $table->decimal('height', 8, 2)->nullable();
            $table->jsonb('metadata')->nullable();
            $table->nullableMorphs('owner');
            $table->timestampsTz();

            $table->unique(['order_id', 'tracking_number']);
            $table->index(['tracking_number']);

            $table->index('metadata', 'jnt_order_parcels_metadata_gin_index', 'gin');
        });
    }
};
