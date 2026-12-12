<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_catalog', function (Blueprint $table) {
            $table->char('supplier_id', 36)->nullable()->after('tenant_id');
            $table->foreign('supplier_id')->references('id')->on('suppliers')->nullOnDelete();
            $table->index('supplier_id', 'idx_catalog_supplier');
        });
    }

    public function down(): void
    {
        Schema::table('inventory_catalog', function (Blueprint $table) {
            $table->dropForeign(['supplier_id']);
            $table->dropIndex('idx_catalog_supplier');
            $table->dropColumn('supplier_id');
        });
    }
};
