<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('branches', function (Blueprint $table) {
            // Primary key UUID
            $table->char('id', 36)->primary()->description('UUID primary key');

            // Foreign key to tenants
            $table->char('tenant_id', 36)->description('FK → tenants.id');

            // Branch info
            $table->string('name', 255)->description('Branch display name');
            $table->text('address')->description('Street address');
            $table->string('city', 100)->description('City name');
            $table->char('country', 2)->description('ISO country code');
            $table->string('timezone', 64)->description('Branch-level timezone');
            $table->char('currency', 3)->description('Branch-level currency');
            $table->string('phone', 30)->nullable()->description('Branch contact phone');
            $table->string('email', 255)->nullable()->description('Branch contact email');

            // Status & operating hours
            $table->boolean('is_active')->default(true)->description('Branch enabled flag');
            $table->json('operating_hours')->nullable()->description('Per-day open/close times');
            $table->softDeletes()->description('Soft delete timestamp');

            // Timestamps
            $table->timestamps(); // created_at, updated_at

            // Foreign key constraint
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
        });

        // Indexes
        Schema::table('branches', function (Blueprint $table) {
            $table->index('tenant_id', 'idx_branches_tenant');
            $table->index(['tenant_id', 'is_active', 'deleted_at'], 'idx_branches_tenant_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branches');
    }
};
