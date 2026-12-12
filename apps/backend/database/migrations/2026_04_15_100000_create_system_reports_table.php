<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Skip if the table already exists (e.g. created manually or migration batch out of sync).
        if (Schema::hasTable('system_reports')) {
            return;
        }

        Schema::create('system_reports', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            // Must match users.id (bigint unsigned), not char(36) — see 0001_01_01_000000_create_users_table
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 20);
            $table->text('description');
            $table->string('severity', 10)->nullable();
            $table->json('metadata')->nullable();
            $table->string('status', 32)->default('new');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'created_at'], 'idx_system_reports_tenant_created');
            $table->index('status', 'idx_system_reports_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('system_reports');
    }
};
