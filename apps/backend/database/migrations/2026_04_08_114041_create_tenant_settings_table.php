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
        Schema::create('tenant_settings', function (Blueprint $table) {
            // Primary key UUID
            $table->char('id', 36)->primary()->description('UUID primary key');

            // Foreign key to tenants
            $table->char('tenant_id', 36)->description('FK → tenants.id');

            // Setting key/value
            $table->string('key', 100)->description('Setting key');
            $table->text('value')->description('Setting value');

            // Timestamps
            $table->timestamps(); // created_at, updated_at

            // Foreign key constraint
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');

            // Unique index for tenant/key combination
            $table->unique(['tenant_id', 'key'], 'idx_tenant_settings_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenant_settings');
    }
};
