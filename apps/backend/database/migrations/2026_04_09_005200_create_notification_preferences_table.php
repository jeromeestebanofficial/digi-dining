<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_preferences', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->unsignedBigInteger('user_id')->comment('FK → users.id');
            $table->string('type', 150)->comment('Notification type identifier');
            $table->tinyInteger('in_app')->comment('Deliver as in-app notification');
            $table->tinyInteger('email')->comment('Deliver as email');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->unique(['user_id', 'type'], 'idx_notif_pref_user_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_preferences');
    }
};
