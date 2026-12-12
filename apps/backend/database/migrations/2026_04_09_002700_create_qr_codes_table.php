<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qr_codes', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('table_id', 36)->comment('FK → tables.id');
            $table->string('token', 255)->comment('Signed token — invalidated on regeneration');
            $table->tinyInteger('is_active')->comment('Only one active QR per table');
            $table->unsignedBigInteger('generated_by')->comment('FK → users.id');
            $table->timestamp('expires_at')->comment('Token expiry — NOT NULL enforced');
            $table->timestamp('invalidated_at')->nullable()->comment('Invalidation timestamp on regeneration');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('table_id')->references('id')->on('tables')->onDelete('cascade');
            $table->foreign('generated_by')->references('id')->on('users')->onDelete('restrict');
            $table->unique('token', 'idx_qr_token');
            $table->index(['table_id', 'is_active'], 'idx_qr_table');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qr_codes');
    }
};
