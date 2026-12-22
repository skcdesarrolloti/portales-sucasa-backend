<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Lo contratado con cada portal, para compararlo con lo usado. La consume la API de Reportes.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_contracts')) {
            Schema::create('portal_contracts', function (Blueprint $table): void {
                $table->id();
                $table->string('portal', 30)->index();
                $table->string('name', 120)->comment('Nombre del plan en el portal');
                $table->string('account', 120)->nullable()->comment('Cuenta o sucursal');
                $table->date('starts_on')->nullable();
                $table->date('ends_on')->nullable();
                $table->unsignedBigInteger('cost')->nullable()->comment('Pesos');
                $table->string('billing', 10)->default('total')->comment('total: de toda la vigencia; month: cada mes');
                $table->string('evidence', 250)->nullable()->comment('Factura o dónde se comprobó');
                $table->string('notes', 500)->nullable();
                $table->json('items')->comment('product, quantity, cycle, used y used_at (lo visto en el portal)');
                $table->json('usage')->nullable()->comment('Lo usado de cada producto, calculado cada hora');
                $table->timestamp('usage_at')->nullable();
                $table->string('updated_by', 150)->nullable();
                $table->timestamp('archived_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_contracts');
    }
};
