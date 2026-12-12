<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * morphs() creates tokenable_id as unsignedBigInteger; Admin uses UUID strings.
     * Store tokenable_id as a string so both User (bigint) and Admin (UUID) work.
     */
    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        $type = Schema::getColumnType('personal_access_tokens', 'tokenable_id');
        if (! in_array($type, ['integer', 'bigint'], true)) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->string('tokenable_id', 36)->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return;
        }

        $type = Schema::getColumnType('personal_access_tokens', 'tokenable_id');
        if ($type !== 'string') {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('tokenable_id')->change();
        });
    }
};
