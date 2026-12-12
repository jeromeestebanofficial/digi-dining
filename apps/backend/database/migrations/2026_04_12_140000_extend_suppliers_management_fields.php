<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->string('supplier_code', 64)->nullable()->after('name');
            $table->string('primary_category', 32)->nullable()->after('supplier_code');
            $table->string('whatsapp', 50)->nullable()->after('phone');
            $table->json('delivery_days')->nullable()->after('address');
            $table->time('order_cutoff_time')->nullable();
            $table->unsignedSmallInteger('lead_time_days')->nullable();
            $table->decimal('min_order_value', 12, 2)->default(0);
            $table->unsignedSmallInteger('payment_terms_days')->default(0);
            $table->string('tax_registration', 120)->nullable();
            $table->text('bank_details')->nullable();
            $table->decimal('default_tax_rate', 6, 3)->nullable();
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->unique(['tenant_id', 'supplier_code'], 'uniq_suppliers_tenant_code');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropUnique('uniq_suppliers_tenant_code');
        });

        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn([
                'supplier_code',
                'primary_category',
                'whatsapp',
                'delivery_days',
                'order_cutoff_time',
                'lead_time_days',
                'min_order_value',
                'payment_terms_days',
                'tax_registration',
                'bank_details',
                'default_tax_rate',
            ]);
        });
    }
};
