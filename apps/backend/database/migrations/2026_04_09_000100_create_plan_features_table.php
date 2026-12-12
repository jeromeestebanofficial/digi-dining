<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_features', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->unsignedBigInteger('plan_id')->comment('FK → plans.id');
            $table->string('feature_key', 150)->comment('Feature identifier e.g. kds.enabled');
            $table->string('feature_value', 255)->comment('Value e.g. true, 10, unlimited');
            $table->timestamp('created_at')->comment('Record creation time');

            $table->foreign('plan_id')->references('id')->on('plans')->onDelete('cascade');
            $table->unique(['plan_id', 'feature_key'], 'idx_pf_plan_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_features');
    }
};
