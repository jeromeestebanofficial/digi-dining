<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('branch_id', 36)->nullable();
            $table->char('supplier_id', 36);
            $table->string('invoice_ref', 120)->nullable();
            $table->date('invoice_date');
            $table->decimal('amount', 12, 2);
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->date('due_date');
            $table->timestamp('paid_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('branch_id')->references('id')->on('branches')->nullOnDelete();
            $table->foreign('supplier_id')->references('id')->on('suppliers')->cascadeOnDelete();
            $table->index(['tenant_id', 'due_date', 'paid_at'], 'idx_sup_inv_tenant_due_paid');
            $table->index(['tenant_id', 'branch_id'], 'idx_sup_inv_tenant_branch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoices');
    }
};
