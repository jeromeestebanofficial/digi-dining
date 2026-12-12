<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_versions', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('hash', 64)->comment('Content hash of menu at publish time');
            $table->timestamp('published_at')->comment('Version publish timestamp');
            $table->unsignedBigInteger('created_by')->comment('FK → users.id');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('created_by')->references('id')->on('users')->onDelete('restrict');
            $table->unique(['branch_id', 'hash'], 'idx_mv_branch_hash');
            $table->index(['tenant_id', 'branch_id'], 'idx_mv_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_versions');
    }
};
