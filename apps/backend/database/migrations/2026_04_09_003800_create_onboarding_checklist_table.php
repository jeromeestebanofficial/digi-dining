<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('onboarding_checklist', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->char('tenant_id', 36)->comment('FK → tenants.id');
            $table->tinyInteger('menu_added')->default(0)->comment('First menu item created');
            $table->tinyInteger('table_added')->default(0)->comment('First table created');
            $table->tinyInteger('staff_invited')->default(0)->comment('First staff invitation sent');
            $table->tinyInteger('payment_configured')->default(0)->comment('Branch payment method configured');
            $table->tinyInteger('test_order_placed')->default(0)->comment('First test order placed');
            $table->timestamp('completed_at')->nullable()->comment('All steps completed timestamp');
            $table->timestamp('reminder_sent_at')->nullable()->comment('48hr reminder email timestamp');
            $table->timestamps();

            $table->foreign('tenant_id')->references('id')->on('tenants')->onDelete('cascade');
            $table->unique('tenant_id', 'idx_checklist_tenant');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_checklist');
    }
};
