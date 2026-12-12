<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_feedback', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('order_id', 36)->comment('FK → orders.id — one feedback per order');
            $table->char('session_id', 36)->nullable()->comment('FK → table_sessions.id');
            $table->unsignedTinyInteger('rating')->comment('1–5 star rating');
            $table->text('comment')->nullable()->comment('Optional customer comment');
            $table->tinyInteger('is_flagged')->comment('Moderation flag');
            $table->timestamp('created_at')->comment('Feedback submission timestamp');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            $table->foreign('session_id')->references('id')->on('table_sessions')->onDelete('set null');
            $table->unique('order_id', 'idx_feedback_order');
            $table->index(['tenant_id', 'branch_id'], 'idx_feedback_tenant_branch');
            $table->index(['branch_id', 'rating', 'created_at'], 'idx_feedback_rating');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_feedback');
    }
};
