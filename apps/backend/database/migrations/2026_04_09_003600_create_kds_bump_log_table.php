<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kds_bump_log', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->unsignedBigInteger('bumped_by')->comment('FK → users.id');
            $table->timestamp('bumped_at')->comment('Bump action timestamp');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('bumped_by')->references('id')->on('users')->onDelete('restrict');
            $table->index('order_id', 'idx_kds_order');
            $table->index(['tenant_id', 'branch_id'], 'idx_kds_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kds_bump_log');
    }
};
