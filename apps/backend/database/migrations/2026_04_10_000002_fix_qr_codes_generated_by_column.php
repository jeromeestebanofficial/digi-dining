<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The original qr_codes migration already created generated_by as
     * unsignedBigInteger with a FK to users.id (also BIGINT UNSIGNED).
     * No column type fix is needed — this migration is intentionally a no-op.
     */
    public function up(): void
    {
        // No-op: column types are already compatible.
    }

    public function down(): void
    {
        // No-op.
    }
};
