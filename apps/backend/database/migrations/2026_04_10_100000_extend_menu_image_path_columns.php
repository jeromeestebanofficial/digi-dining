<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * S3 / CloudFront public URLs can exceed 500 characters (MySQL).
     * SQLite (tests) keeps original column definition.
     */
    public function up(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE menu_categories MODIFY image_path VARCHAR(2048) NULL');
        DB::statement('ALTER TABLE menu_items MODIFY image_path VARCHAR(2048) NULL');
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::statement('ALTER TABLE menu_categories MODIFY image_path VARCHAR(500) NULL');
        DB::statement('ALTER TABLE menu_items MODIFY image_path VARCHAR(500) NULL');
    }
};
