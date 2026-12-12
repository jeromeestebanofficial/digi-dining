<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            // Primary key UUID
            $table->char('id', 36)->primary()->description('UUID primary key');

            // Tenant info
            $table->string('name', 255)->description('Business / brand name');
            $table->string('slug', 100)->unique()->description('URL-safe brand slug');
            $table->string('subdomain', 100)->unique()->description('Subdomain — immutable after creation');
            $table->string('logo_path', 500)->nullable()->description('Object storage path to logo');

            // Contact
            $table->string('email', 255)->description('Primary owner email');
            $table->string('phone', 30)->nullable()->description('Business phone');

            // Localization
            $table->char('country', 2)->description('ISO 3166-1 alpha-2 country code');
            $table->string('timezone', 64)->default('UTC')->description('IANA timezone');
            $table->char('currency', 3)->default('USD')->description('Default ISO currency');

            // Status & tracking
            $table->boolean('is_active')->default(true)->description('Tenant enabled flag');
            $table->timestamp('onboarding_completed_at')->nullable()->description('Checklist completed timestamp');
            $table->softDeletes()->description('Soft delete timestamp');

            // Timestamps
            $table->timestamps(); // created_at and updated_at
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
