<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->string('name', 150)->comment('e.g. orders.create, payments.refund');
            $table->string('group', 100)->comment('Grouping label e.g. orders, payments');
            $table->string('description', 255)->nullable()->comment('Human-readable description');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->unique('name', 'idx_permissions_name');
            $table->index('group', 'idx_permissions_group');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
