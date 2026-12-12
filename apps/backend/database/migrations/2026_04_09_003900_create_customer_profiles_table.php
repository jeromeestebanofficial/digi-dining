<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_profiles', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('email', 255)->comment('Customer email — opt-in only');
            $table->string('phone', 30)->nullable()->comment('Customer phone — opt-in only');
            $table->timestamp('opted_in_at')->comment('Explicit consent timestamp');
            $table->softDeletes()->comment('GDPR deletion — soft delete');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->unique(['tenant_id', 'email'], 'idx_cp_tenant_email');
            $table->index(['tenant_id', 'branch_id'], 'idx_cp_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_profiles');
    }
};
