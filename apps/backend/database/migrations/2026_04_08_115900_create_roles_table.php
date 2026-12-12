<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->string('name', 50);           // 'owner' | 'manager' | 'staff'
            $table->string('display_name', 100);
            $table->boolean('is_system')->default(false);
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->unique(['tenant_id', 'name'], 'idx_roles_tenant_name');
            $table->index('tenant_id', 'idx_roles_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
