<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plan_history', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('subscription_id', 36)->comment('FK → subscriptions.id');
            $table->unsignedBigInteger('from_plan_id')->comment('FK → plans.id (previous)');
            $table->unsignedBigInteger('to_plan_id')->comment('FK → plans.id (new)');
            $table->char('changed_by', 36)->nullable()->comment('FK → admins.id — null for auto changes');
            $table->text('reason')->nullable()->comment('Reason for plan change');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('subscription_id')->references('id')->on('subscriptions')->onDelete('cascade');
            $table->foreign('from_plan_id')->references('id')->on('plans')->onDelete('restrict');
            $table->foreign('to_plan_id')->references('id')->on('plans')->onDelete('restrict');
            $table->foreign('changed_by')->references('id')->on('admins')->onDelete('set null');
            $table->index('subscription_id', 'idx_sph_subscription');
            $table->index('tenant_id', 'idx_sph_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plan_history');
    }
};
