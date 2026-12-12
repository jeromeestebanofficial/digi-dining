<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tables', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('name', 100)->comment('Table label e.g. Table 4, Bar 2');
            $table->unsignedTinyInteger('capacity')->nullable()->comment('Seating capacity');
            $table->tinyInteger('is_active')->comment('Table in use flag');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->index(['tenant_id', 'branch_id'], 'idx_tables_tenant_branch');
            $table->index(['branch_id', 'is_active', 'deleted_at'], 'idx_tables_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tables');
    }
};
