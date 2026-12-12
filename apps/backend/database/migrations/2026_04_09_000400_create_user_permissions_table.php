<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_permissions', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->unsignedBigInteger('user_id')->comment('FK → users.id');
            $table->char('permission_id', 36)->comment('FK → permissions.id');
            $table->tinyInteger('granted')->comment('1 = grant override, 0 = deny override');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('user_id')->references('id')->on('users')->onDelete('cascade');
            $table->foreign('permission_id')->references('id')->on('permissions')->onDelete('cascade');
            $table->unique(['tenant_id', 'user_id', 'permission_id'], 'idx_user_perms_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_permissions');
    }
};
