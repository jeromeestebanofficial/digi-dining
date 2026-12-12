<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->nullable()->comment('FK → tenants.id — null for Super Admin actions');
            $table->enum('actor_type', ['user', 'admin', 'system'])->comment('Who performed the action');
            $table->char('actor_id', 36)->nullable()->comment('Polymorphic — user or admin ID');
            $table->string('action', 150)->comment('e.g. role.assigned, payment.refunded');
            $table->string('resource_type', 100)->comment('Affected model e.g. orders, users');
            $table->char('resource_id', 36)->nullable()->comment('Affected record ID');
            $table->json('before')->nullable()->comment('Changed fields snapshot — before');
            $table->json('after')->nullable()->comment('Changed fields snapshot — after');
            $table->unsignedInteger('payload_size')->nullable()->comment('Byte size of before+after for monitoring');
            $table->string('ip_address', 45)->nullable()->comment('Actor IP address');
            $table->text('user_agent')->nullable()->comment('Actor User-Agent string');
            $table->json('metadata')->nullable()->comment('Additional context payload');
            $table->timestamp('created_at')->comment('Action timestamp — append-only, never updated');

            $table->index('tenant_id', 'idx_audit_tenant');
            $table->index(['actor_type', 'actor_id'], 'idx_audit_actor');
            $table->index(['resource_type', 'resource_id'], 'idx_audit_resource');
            $table->index('action', 'idx_audit_action');
            $table->index(['tenant_id', 'created_at'], 'idx_audit_tenant_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};
