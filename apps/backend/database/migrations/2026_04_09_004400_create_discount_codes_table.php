<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('discount_codes', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->nullable()->comment('FK → branches.id — null = all branches');
            $table->string('code', 100)->comment('Redemption code — UNIQUE per tenant');
            $table->enum('type', ['percentage', 'fixed'])->comment('Discount calculation type');
            $table->decimal('value', 10, 2)->comment('Discount amount or percentage');
            $table->decimal('min_order_amount', 10, 2)->nullable()->comment('Minimum order value to apply');
            $table->unsignedInteger('max_uses')->nullable()->comment('Total redemption cap — null = unlimited');
            $table->unsignedInteger('uses_count')->default(0)->comment('Actual redemption count');
            $table->unsignedInteger('version')->default(1)->comment('Optimistic lock version — increment on update');
            $table->tinyInteger('is_active')->comment('Code active flag');
            $table->timestamp('valid_from')->nullable()->comment('Validity start timestamp');
            $table->timestamp('valid_until')->nullable()->comment('Validity end timestamp');
            $table->softDeletes()->comment('Soft delete timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('set null');
            $table->unique(['tenant_id', 'code'], 'idx_discount_tenant_code');
            $table->index(['is_active', 'valid_until'], 'idx_discount_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_codes');
    }
};
