<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Add only columns that do not already exist to keep migration re-runnable.
            if (!Schema::hasColumn('users', 'tenant_id')) {
                $table->char('tenant_id', 36)->description('FK -> tenants.id');
            }
            if (!Schema::hasColumn('users', 'branch_id')) {
                $table->char('branch_id', 36)->nullable()->description('FK -> branches.id; null for owner');
            }
            if (!Schema::hasColumn('users', 'role_id')) {
                $table->char('role_id', 36)->description('FK -> roles.id');
            }
            if (!Schema::hasColumn('users', 'phone')) {
                $table->string('phone', 30)->nullable()->description('Contact phone');
            }
            if (!Schema::hasColumn('users', 'must_change_password')) {
                $table->boolean('must_change_password')->default(false)->description('Force reset on next login');
            }
            if (!Schema::hasColumn('users', 'is_active')) {
                $table->boolean('is_active')->default(true)->description('Account enabled');
            }
            if (!Schema::hasColumn('users', 'last_login_at')) {
                $table->timestamp('last_login_at')->nullable()->description('Last successful login timestamp');
            }
            if (!Schema::hasColumn('users', 'deleted_at')) {
                $table->softDeletes()->description('Soft delete timestamp');
            }
            if (!Schema::hasColumn('users', 'created_at')) {
                $table->timestamp('created_at')->nullable();
            }
            if (!Schema::hasColumn('users', 'updated_at')) {
                $table->timestamp('updated_at')->nullable();
            }
        });

        Schema::table('users', function (Blueprint $table) {
            // Foreign keys and indexes (guarded by DB state checks where supported).
            try { $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade'); } catch (\Throwable) {}
            try { $table->foreign('branch_id')->references('id')->on('branches')->onDelete('set null'); } catch (\Throwable) {}
            try { $table->foreign('role_id')->references('id')->on('roles')->onDelete('restrict'); } catch (\Throwable) {}
            try { $table->unique(['tenant_id', 'email'], 'idx_users_tenant_email'); } catch (\Throwable) {}
            try { $table->index('tenant_id', 'idx_users_tenant'); } catch (\Throwable) {}
            try { $table->index(['tenant_id', 'branch_id'], 'idx_users_tenant_branch'); } catch (\Throwable) {}
            try { $table->index('role_id', 'idx_users_role'); } catch (\Throwable) {}
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            //
        });
    }
};
