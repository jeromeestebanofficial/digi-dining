<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->char('role_id', 36)->comment('FK → roles.id');
            $table->unsignedBigInteger('invited_by')->comment('FK → users.id');
            $table->string('email', 255)->comment('Invitee email address');
            $table->string('token', 255)->comment('One-time signed token');
            $table->enum('status', ['pending', 'accepted', 'expired', 'revoked'])->comment('Current invite state');
            $table->unsignedTinyInteger('resend_count')->default(0)->comment('Number of times resent');
            $table->timestamp('expires_at')->comment('Token expiry — 48hr window');
            $table->timestamp('accepted_at')->nullable()->comment('Timestamp of acceptance');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->foreign('role_id')->references('id')->on('roles')->onDelete('restrict');
            $table->foreign('invited_by')->references('id')->on('users')->onDelete('restrict');
            $table->unique('token', 'idx_invitations_token');
            $table->index(['tenant_id', 'email'], 'idx_invitations_tenant_email');
            $table->index(['status', 'expires_at'], 'idx_invitations_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
