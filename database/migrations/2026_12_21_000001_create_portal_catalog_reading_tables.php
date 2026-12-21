<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lectura diaria del catálogo de cada portal (portals:read-catalog). La consume la API de Reportes.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_catalog_readings')) {
            Schema::create('portal_catalog_readings', function (Blueprint $table): void {
                $table->id();
                $table->string('portal', 30);
                $table->string('environment', 30);
                $table->string('status', 20)->comment('ok, partial, error');
                $table->string('coverage', 20)->nullable()->comment('complete, partial, references');
                $table->unsignedInteger('listings')->nullable();
                $table->unsignedInteger('unique_references')->nullable();
                $table->unsignedInteger('failed_checks')->default(0);
                $table->json('quota')->nullable();
                $table->string('error', 300)->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->index(['portal', 'environment', 'id'], 'portal_catalog_readings_latest');
            });
        }

        if (! Schema::hasTable('portal_catalog_listings')) {
            Schema::create('portal_catalog_listings', function (Blueprint $table): void {
                $table->id();
                $table->string('portal', 30);
                $table->string('environment', 30);
                $table->string('reference', 150)->comment('Identificador exacto en el portal');
                $table->string('code', 60)->nullable()->comment('Código SKC');
                $table->string('operation', 10)->nullable()->comment('sale, rent, both');
                $table->boolean('active')->default(true);
                $table->unsignedSmallInteger('copies')->default(1);
                $table->unsignedBigInteger('sale_price')->nullable();
                $table->unsignedBigInteger('rent_price')->nullable();
                $table->unsignedBigInteger('admin_price')->nullable();
                $table->unsignedSmallInteger('photos')->nullable();
                $table->boolean('boosted')->nullable();
                $table->string('url', 500)->nullable();
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamp('removed_at')->nullable();
                $table->unique(['portal', 'environment', 'reference'], 'portal_catalog_listings_reference');
                $table->index('code');
            });
        }

        if (! Schema::hasTable('portal_catalog_changes')) {
            Schema::create('portal_catalog_changes', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('listing_id')->index();
                $table->unsignedBigInteger('reading_id')->index();
                $table->string('field', 20);
                $table->string('old_value', 60)->nullable();
                $table->string('new_value', 60)->nullable();
                $table->timestamp('changed_at')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_catalog_changes');
        Schema::dropIfExists('portal_catalog_listings');
        Schema::dropIfExists('portal_catalog_readings');
    }
};
