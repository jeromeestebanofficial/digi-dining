<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('two_factor_recovery_cases', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->string('recoverable_type', 32);
            $table->string('recoverable_id', 36);
            $table->char('opened_by_admin_id', 36)->nullable();
            $table->char('decided_by_admin_id', 36)->nullable();
            $table->string('status', 32)->default('opened');
            $table->text('reason')->nullable();
            $table->text('verification_notes')->nullable();
            $table->timestamp('cooldown_ends_at')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['recoverable_type', 'recoverable_id'], 'idx_tfa_recovery_cases_owner');
            $table->index(['status', 'cooldown_ends_at'], 'idx_tfa_recovery_cases_status');
            $table->foreign('opened_by_admin_id')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('decided_by_admin_id')->references('id')->on('admins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('two_factor_recovery_cases');
    }
};
