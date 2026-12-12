<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tax_group_rates had a UUID `id` PK but Laravel pivot sync() does not set it → MySQL 1364.
 * Use composite primary key (standard for pivot tables).
 *
 * MySQL: the unique index on (tax_group_id, tax_rate_id) may back FK checks — drop FKs first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('tax_group_rates') || ! Schema::hasColumn('tax_group_rates', 'id')) {
            return;
        }

        Schema::table('tax_group_rates', function (Blueprint $table) {
            $table->dropForeign(['tax_group_id']);
            $table->dropForeign(['tax_rate_id']);
        });

        Schema::table('tax_group_rates', function (Blueprint $table) {
            $table->dropUnique('idx_tax_group_rate_unique');
        });

        Schema::table('tax_group_rates', function (Blueprint $table) {
            $table->dropColumn('id');
        });

        Schema::table('tax_group_rates', function (Blueprint $table) {
            $table->primary(['tax_group_id', 'tax_rate_id']);
        });

        Schema::table('tax_group_rates', function (Blueprint $table) {
            $table->foreign('tax_group_id')->references('id')->on('tax_groups')->onDelete('cascade');
            $table->foreign('tax_rate_id')->references('id')->on('tax_rates')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        // Forward-only: re-adding UUID `id` per row is unsafe; restore from backup if rollback is required.
    }
};
