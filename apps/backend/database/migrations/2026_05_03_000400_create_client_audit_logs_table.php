<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client-side audit events sampled from the device's Dexie `audit` table.
 *
 * Each device periodically POSTs a batch of `AuditEntry` rows to
 * `POST /api/v1/sync/audit`. The server stores them verbatim for
 * observability (conflict rates, sync latency, cash reconciliation tracking)
 * without modifying any authoritative data.
 *
 * Rows in this table are append-only and never affect business logic.
 * They can be pruned after a retention window (e.g. 90 days) by a scheduled job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('client_audit_logs', function (Blueprint $t) {
            $t->id();
            $t->char('tenant_id', 36)->index()->comment('FK → tenants.id');
            $t->char('branch_id', 36)->nullable()->index()->comment('FK → branches.id');
            $t->string('device_id', 64)->index()->comment('Client-generated stable device identifier');
            $t->unsignedBigInteger('user_id')->nullable()->index()->comment('Acting user at time of event');

            $t->unsignedBigInteger('client_at')->comment('Client ms-epoch timestamp of the event');
            $t->string('action', 128)->comment('e.g. order.create, sync.conflict.server_won, payment.cash.offline');
            $t->string('entity', 64)->comment('Logical entity type: order, payment, table_session, kds');
            $t->char('entity_uuid', 36)->index()->comment('UUID of the affected entity');
            $t->json('detail')->nullable()->comment('Arbitrary JSON payload from the client audit row');

            $t->timestamp('received_at')->useCurrent()->index();

            $t->index(['tenant_id', 'branch_id', 'received_at'], 'idx_cal_tenant_branch_received');
            $t->index(['tenant_id', 'action', 'received_at'], 'idx_cal_tenant_action_received');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('client_audit_logs');
    }
};
