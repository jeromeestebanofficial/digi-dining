<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_summaries', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->char('branch_id', 36)->comment('FK → branches.id');
            $table->date('summary_date')->comment('Date this summary covers');
            $table->unsignedInteger('total_orders')->comment('Total orders placed');
            $table->decimal('total_revenue', 12, 2)->comment('Gross revenue');
            $table->decimal('total_tax', 12, 2)->comment('Total tax collected');
            $table->decimal('total_refunds', 12, 2)->comment('Total refund amount');
            $table->unsignedInteger('total_voids')->comment('Count of voided orders');
            $table->unsignedInteger('total_transactions')->comment('Count of completed payments');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->foreign('branch_id')->references('id')->on('branches')->onDelete('cascade');
            $table->unique(['tenant_id', 'branch_id', 'summary_date'], 'idx_daily_tenant_branch_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_summaries');
    }
};
