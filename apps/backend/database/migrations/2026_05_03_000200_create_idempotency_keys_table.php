<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Server-side idempotency cache. Every state-mutating call (POST/PATCH/DELETE)
 * may carry an `Idempotency-Key` header (or `idempotency_key` body field for
 * legacy compatibility). The middleware caches the response by
 * (tenant_id, key, route) for 48h and replays the same response on retries.
 *
 * Uniqueness of (tenant_id, key, route) lets the SAME client key be reused
 * across DIFFERENT routes (e.g. an Idempotency-Key per outbox op_id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $t) {
            $t->char('id', 36)->primary()->comment('UUID primary key');
            $t->string('key', 128)->comment('Client-provided Idempotency-Key value');
            $t->char('tenant_id', 36)->comment('FK → tenants.id (scoped dedup)');
            $t->char('branch_id', 36)->nullable()->comment('FK → branches.id (informational)');
            $t->unsignedBigInteger('user_id')->nullable()->comment('FK → users.id (informational, set when authenticated)');
            $t->string('route', 191)->comment('METHOD + route URI template, e.g. "POST api/v1/orders"');
            $t->char('request_hash', 64)->comment('sha256 of canonical request body — replay with different body → 409');
            $t->unsignedSmallInteger('response_status')->comment('Cached HTTP status (e.g. 200, 201, 409)');
            $t->json('response_body')->comment('Cached JSON response body to replay');
            $t->timestamp('expires_at')->index()->comment('Pruned by daily scheduler when past');
            $t->timestamps();

            $t->unique(['tenant_id', 'key', 'route'], 'idx_idem_tenant_key_route');
            $t->index(['tenant_id', 'created_at'], 'idx_idem_tenant_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
