<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->string('po_number', 40)->nullable()->after('id');
            $table->string('supplier_invoice_ref', 120)->nullable()->after('supplier_id');
            $table->boolean('tax_exempt')->default(false)->after('notes');
            $table->decimal('subtotal', 12, 2)->default(0)->after('tax_exempt');
            $table->decimal('tax_amount', 12, 2)->default(0)->after('subtotal');
        });

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->boolean('is_taxable')->default(true)->after('total_cost');
        });

        Schema::create('delivery_discrepancies', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->char('tenant_id', 36);
            $table->char('purchase_order_id', 36);
            $table->char('purchase_order_line_id', 36);
            $table->char('catalog_item_id', 36);
            $table->string('discrepancy_type', 24);
            $table->decimal('quantity', 12, 3);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('purchase_order_id')->references('id')->on('purchase_orders')->cascadeOnDelete();
            $table->foreign('purchase_order_line_id')->references('id')->on('purchase_order_lines')->cascadeOnDelete();
            $table->foreign('catalog_item_id')->references('id')->on('inventory_catalog')->cascadeOnDelete();
            $table->index(['tenant_id', 'purchase_order_id'], 'idx_dd_tenant_po');
        });

        $this->backfillPoNumbers();

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->unique(['tenant_id', 'po_number'], 'uniq_po_tenant_po_number');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropUnique('uniq_po_tenant_po_number');
        });

        Schema::dropIfExists('delivery_discrepancies');

        Schema::table('purchase_order_lines', function (Blueprint $table) {
            $table->dropColumn('is_taxable');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn(['po_number', 'supplier_invoice_ref', 'tax_exempt', 'subtotal', 'tax_amount']);
        });
    }

    private function backfillPoNumbers(): void
    {
        $rows = DB::table('purchase_orders')->select('id', 'tenant_id', 'created_at')->orderBy('created_at')->get();
        $perTenantYear = [];
        foreach ($rows as $row) {
            $y = (int) date('Y', strtotime($row->created_at));
            $key = $row->tenant_id . '|' . $y;
            $perTenantYear[$key] = ($perTenantYear[$key] ?? 0) + 1;
            $n = str_pad((string) $perTenantYear[$key], 3, '0', STR_PAD_LEFT);
            $poNumber = 'PO-' . $y . '-' . $n;
            DB::table('purchase_orders')->where('id', $row->id)->update(['po_number' => $poNumber]);
        }
    }
};
