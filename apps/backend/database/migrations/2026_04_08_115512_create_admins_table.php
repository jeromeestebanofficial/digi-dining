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
        Schema::create('admins', function (Blueprint $table) {
            // Primary key UUID
            $table->char('id', 36)->primary()->description('UUID primary key');

            // Admin info
            $table->string('name', 255)->description('Admin full name');
            $table->string('email', 255)->unique('idx_admins_email')->description('Login email');
            $table->string('password', 255)->description('Bcrypt hashed password');

            // Status & activity
            $table->boolean('is_active')->default(true)->description('Account enabled flag');
            $table->timestamp('last_login_at')->nullable()->description('Last successful login');
            $table->softDeletes()->description('Soft delete timestamp');

            // Timestamps
            $table->timestamps(); // created_at, updated_at
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('admins');
    }
};
