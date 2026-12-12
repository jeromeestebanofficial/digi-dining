<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_status_history', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('order_id', 36)->comment('FK → orders.id');
            $table->string('from_status', 50)->nullable()->comment('Previous status — null for first transition');
            $table->string('to_status', 50)->comment('New status');
            $table->unsignedBigInteger('changed_by')->nullable()->comment('FK → users.id — null for system transitions');
            $table->text('reason')->nullable()->comment('Required for canceled and voided');
            $table->timestamp('created_at')->comment('Transition timestamp — append-only');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('changed_by')->references('id')->on('users')->onDelete('set null');
            $table->index('order_id', 'idx_osh_order');
            $table->index('tenant_id', 'idx_osh_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_status_history');
    }
};
