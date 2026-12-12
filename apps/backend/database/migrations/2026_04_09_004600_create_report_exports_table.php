<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('report_exports', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->nullable()->comment('FK → branches.id — null for all-branch export');
            $table->unsignedBigInteger('requested_by')->comment('FK → users.id');
            $table->enum('type', ['csv', 'pdf'])->comment('Export format');
            $table->string('report_type', 100)->comment('e.g. sales_summary, top_items');
            $table->json('filters')->nullable()->comment('Date range and filter parameters');
            $table->enum('status', ['queued', 'processing', 'ready', 'failed'])->comment('Export job state');
            $table->string('file_path', 500)->nullable()->comment('Object storage path when ready');
            $table->timestamp('expires_at')->nullable()->comment('Download link expiry');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('set null');
            $table->foreign('requested_by')->references('id')->on('users')->onDelete('restrict');
            $table->index(['tenant_id', 'branch_id'], 'idx_re_tenant_branch');
            $table->index(['status', 'expires_at'], 'idx_re_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};
