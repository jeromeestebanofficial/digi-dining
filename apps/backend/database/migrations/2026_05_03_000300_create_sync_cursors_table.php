<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-(device, branch, entity) sync cursor used by /v1/sync/pull. Stored
 * server-side so devices can recover after cache wipe (cursor is the source
 * of truth for "what have I already pulled?").
 *
 * `last_pulled_at` is the high-watermark `updated_at` from the last delta;
 * `last_version` is the high-watermark `version` (used for entities like
 * kds_bump_log that may have collisions on the same second).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sync_cursors', function (Blueprint $t) {
            $t->char('id', 36)->primary()->comment('UUID primary key');
            $t->char('tenant_id', 36)->comment('FK → tenants.id');
            $t->char('branch_id', 36)->comment('FK → branches.id');
            $t->string('device_id', 64)->comment('Client-generated stable device identifier (persisted in Dexie meta)');
            $t->string('entity', 32)->comment('Entity name: orders | order_items | payments | table_sessions | kds_bump_log | menu_items');
            $t->timestamp('last_pulled_at')->nullable()->comment('High-watermark updated_at from last successful pull');
            $t->unsignedBigInteger('last_version')->default(0)->comment('High-watermark version from last successful pull');
            $t->timestamps();

            $t->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $t->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $t->unique(['tenant_id', 'branch_id', 'device_id', 'entity'], 'idx_sync_cursor_unique');
            $t->index(['device_id', 'entity'], 'idx_sync_cursor_device_entity');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_cursors');
    }
};
