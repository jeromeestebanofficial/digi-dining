<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rate_limit_log', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->string('key', 255)->comment('Rate limit key e.g. login:ip:1.2.3.4');
            $table->unsignedSmallInteger('attempts')->comment('Attempt count within window');
            $table->timestamp('reset_at')->comment('Window reset timestamp');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->unique('key', 'idx_rll_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_limit_log');
    }
};
