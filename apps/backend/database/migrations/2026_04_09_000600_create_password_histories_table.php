<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('password_histories', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->unsignedBigInteger('user_id')->comment('FK → users.id');
            $table->string('password_hash', 255)->comment('Bcrypt hash of old password');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->index(['user_id', 'created_at'], 'idx_ph_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('password_histories');
    }
};
