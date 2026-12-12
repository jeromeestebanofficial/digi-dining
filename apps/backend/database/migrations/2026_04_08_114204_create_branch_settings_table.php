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
        Schema::create('branch_settings', function (Blueprint $table) {
// Primary key UUID
            $table->char('id', 36)->primary()->description('UUID primary key');

            // Foreign keys
            $table->char('branch_id', 36)->description('FK → branches.id');
            $table->char('tenant_id', 36)->description('FK → tenants.id');

            // Setting key/value
            $table->string('key', 100)->description('Setting key');
            $table->text('value')->description('Setting value');

            // Timestamps
            $table->timestamps(); // created_at, updated_at

            // Foreign key constraints
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');

            // Unique index on branch_id + key
            $table->unique(['branch_id', 'key'], 'idx_branch_settings_lookup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('branch_settings');
    }
};
