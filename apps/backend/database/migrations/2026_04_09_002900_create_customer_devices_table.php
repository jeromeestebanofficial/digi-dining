<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_devices', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('session_id', 36)->nullable()->comment('FK → table_sessions.id');
            $table->string('device_fingerprint', 255)->comment('Browser/device fingerprint hash');
            $table->text('user_agent')->nullable()->comment('HTTP User-Agent string');
            $table->string('ip_address', 45)->comment('IPv4 or IPv6 address');
            $table->timestamp('last_seen_at')->comment('Last activity timestamp');
            $table->timestamp('feedback_submitted_at')->nullable()->comment('Rate-limit anchor for feedback');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('session_id')->references('id')->on('table_sessions')->onDelete('set null');
            $table->index(['device_fingerprint', 'branch_id'], 'idx_cdev_fingerprint');
            $table->index(['tenant_id', 'branch_id'], 'idx_cdev_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_devices');
    }
};
