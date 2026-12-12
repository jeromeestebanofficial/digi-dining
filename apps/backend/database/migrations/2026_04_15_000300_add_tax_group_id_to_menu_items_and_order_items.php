<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('menu_items', function (Blueprint $table) {
            $table->char('tax_group_id', 36)
                ->nullable()
                ->after('tax_rate_id')
                ->comment('FK → tax_groups.id — takes precedence over tax_rate_id when set');

            $table->foreign('tax_group_id')
                ->references('id')
                ->on('tax_groups')
                ->onDelete('set null');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->char('tax_group_id', 36)
                ->nullable()
                ->after('tax_rate_id')
                ->comment('Snapshot of menu item tax group at order time');

            $table->foreign('tax_group_id')
                ->references('id')
                ->on('tax_groups')
                ->onDelete('set null');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropForeign(['tax_group_id']);
            $table->dropColumn('tax_group_id');
        });

        Schema::table('menu_items', function (Blueprint $table) {
            $table->dropForeign(['tax_group_id']);
            $table->dropColumn('tax_group_id');
        });
    }
};
