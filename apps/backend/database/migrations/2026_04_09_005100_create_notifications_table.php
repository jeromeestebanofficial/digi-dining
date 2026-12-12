<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->unsignedBigInteger('user_id')->comment('FK → users.id');
            $table->string('type', 150)->comment('Notification class identifier');
            $table->string('title', 255)->comment('Display title');
            $table->text('body')->comment('Notification body text');
            $table->json('data')->nullable()->comment('Contextual payload e.g. order_id');
            $table->timestamp('read_at')->nullable()->comment('Read timestamp — null = unread');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->index(['user_id', 'read_at'], 'idx_notif_user_unread');
            $table->index(['tenant_id', 'user_id', 'created_at'], 'idx_notif_tenant_user_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
