<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_groups', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('name', 100)->comment('Display name e.g. Standard Dine-In Group');
            $table->text('description')->nullable()->comment('Optional internal notes');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->index(['tenant_id', 'branch_id'], 'idx_tax_group_tenant_branch');
        });

        Schema::create('tax_group_rates', function (Blueprint $table) {
            $table->char('tax_group_id', 36)->comment('FK → tax_groups.id');
            $table->char('tax_rate_id', 36)->comment('FK → tax_rates.id');
            $table->timestamps();

            $table->foreign('tax_group_id')->references('id')->on('tax_groups')->onDelete('cascade');
            $table->foreign('tax_rate_id')->references('id')->on('tax_rates')->onDelete('cascade');
            $table->primary(['tax_group_id', 'tax_rate_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_group_rates');
        Schema::dropIfExists('tax_groups');
    }
};
