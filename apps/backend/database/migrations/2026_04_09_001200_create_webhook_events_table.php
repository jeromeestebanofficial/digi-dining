<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            $table->char('id', 36)->primary()->comment('UUID primary key');
            $table->string('stripe_event_id', 255)->comment('Stripe event ID — idempotency key');
            $table->string('type', 100)->comment('e.g. invoice.paid, payment_intent.succeeded');
            $table->json('payload')->comment('Full Stripe event payload');
            $table->enum('status', ['received', 'processed', 'failed', 'skipped'])->comment('Processing state');
            $table->unsignedTinyInteger('attempts')->default(0)->comment('Number of processing attempts');
            $table->text('last_error')->nullable()->comment('Last processing error message');
            $table->timestamp('processed_at')->nullable()->comment('Successful processing timestamp');
            $table->timestamps();

            $table->unique('stripe_event_id', 'idx_webhooks_stripe_event');
            $table->index(['type', 'status', 'created_at'], 'idx_webhooks_type_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
