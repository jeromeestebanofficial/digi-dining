<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('impersonation_logs', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('admin_id', 36)->comment('FK → admins.id');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->unsignedBigInteger('target_user_id')->comment('FK → users.id');
            $table->text('reason')->nullable()->comment('Stated reason for impersonation');
            $table->string('ip_address', 45)->comment('Admin IP at session start');
            $table->timestamp('started_at')->comment('Session start timestamp');
            $table->timestamp('ended_at')->nullable()->comment('Session end timestamp');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('admin_id')->references('id')->on('admins')->onDelete('restrict');
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('target_user_id')->references('id')->on('users')->onDelete('restrict');
            $table->index('admin_id', 'idx_imp_admin');
            $table->index('tenant_id', 'idx_imp_tenant');
            $table->index('created_at', 'idx_imp_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('impersonation_logs');
    }
};
