<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_payment_methods', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->enum('method', ['stripe', 'cash', 'bank_transfer'])->comment('Accepted payment method');
            $table->tinyInteger('is_active')->comment('Method enabled for this branch');
            $table->tinyInteger('is_default')->comment('Default checkout method');
            $table->json('config')->nullable()->comment('Method-specific configuration');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->unique(['branch_id', 'method'], 'idx_bpm_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_payment_methods');
    }
};
