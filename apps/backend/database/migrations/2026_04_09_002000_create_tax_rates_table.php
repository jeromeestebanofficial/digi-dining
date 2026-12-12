<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_rates', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->string('name', 100)->comment('Tax name e.g. VAT');
            $table->decimal('rate', 5, 4)->comment('Rate as decimal e.g. 0.0700 = 7%');
            $table->enum('type', ['inclusive', 'exclusive'])->comment('Included in or added to price');
            $table->tinyInteger('is_active')->comment('Applied to new orders flag');
            $table->smallInteger('sort_order')->comment('Application ordering');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->index(['tenant_id', 'branch_id'], 'idx_tax_tenant_branch');
            $table->index(['branch_id', 'is_active'], 'idx_tax_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rates');
    }
};
