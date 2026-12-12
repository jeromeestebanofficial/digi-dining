<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('login_attempts', function (Blueprint $table) {
            $table->bigIncrements('id')->comment('Auto-increment PK — high-volume table');
            $table->string('email', 255)->comment('Login email attempted');
            $table->string('ip_address', 45)->comment('Request IP address');
            $table->text('user_agent')->nullable()->comment('HTTP User-Agent string');
            $table->tinyInteger('success')->comment('1 = successful login');
            $table->string('failure_reason', 100)->nullable()->comment('e.g. wrong_password, account_locked');
            $table->timestamp('created_at')->comment('Attempt timestamp — append-only');

            $table->index(['email', 'created_at'], 'idx_login_email');
            $table->index(['ip_address', 'created_at'], 'idx_login_ip');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_attempts');
    }
};
