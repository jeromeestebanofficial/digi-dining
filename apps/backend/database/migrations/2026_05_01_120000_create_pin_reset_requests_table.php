<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pin_reset_requests', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('branch_id', 36);
            $table->unsignedBigInteger('requestor_user_id');
            $table->string('status', 20)->comment('pending | approved | rejected');
            $table->unsignedBigInteger('reviewer_user_id')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('requestor_user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('reviewer_user_id')->references('id')->on('users')->onDelete('set null');

            $table->index(['tenant_id', 'branch_id', 'status'], 'idx_pin_reset_tenant_branch_status');
            $table->index(['requestor_user_id', 'status'], 'idx_pin_reset_requestor_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pin_reset_requests');
    }
};
