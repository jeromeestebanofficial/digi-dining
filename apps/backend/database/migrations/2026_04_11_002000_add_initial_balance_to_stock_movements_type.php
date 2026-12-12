<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE stock_movements MODIFY COLUMN `type` ENUM('restock','sale','void','manual_adjustment','waste','initial_balance') NOT NULL COMMENT 'Movement type'");
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE stock_movements MODIFY COLUMN `type` ENUM('restock','sale','void','manual_adjustment','waste') NOT NULL COMMENT 'Movement type'");
        }
    }
};
