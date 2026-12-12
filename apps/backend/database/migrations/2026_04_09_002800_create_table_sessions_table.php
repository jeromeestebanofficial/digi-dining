<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('table_sessions', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('table_id', 36)->comment('FK → tables.id');
            $table->char('qr_code_id', 36)->comment('FK → qr_codes.id');
            $table->char('menu_version_id', 36)->nullable()->comment('FK → menu_versions.id');
            $table->string('token', 255)->comment('Session token — scoped to table');
            $table->enum('status', ['active', 'closed', 'expired'])->comment('Session lifecycle state');
            $table->timestamp('opened_at')->comment('Session start timestamp');
            $table->timestamp('closed_at')->nullable()->comment('Session close timestamp');
            $table->timestamp('expires_at')->comment('Auto-expiry timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('table_id')->references('id')->on('tables')->onDelete('cascade');
            $table->foreign('qr_code_id')->references('id')->on('qr_codes')->onDelete('restrict');
            $table->foreign('menu_version_id')->references('id')->on('menu_versions')->onDelete('set null');
            $table->unique('token', 'idx_tsess_token');
            $table->index(['table_id', 'status'], 'idx_tsess_table');
            $table->index(['tenant_id', 'branch_id'], 'idx_tsess_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('table_sessions');
    }
};
