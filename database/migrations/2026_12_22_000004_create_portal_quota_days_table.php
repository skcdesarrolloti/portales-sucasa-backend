<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Una foto por día de cada producto contratado: sin ella, lo usado ayer se pierde al recalcular hoy. La consume Reportes.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_quota_days')) {
            Schema::create('portal_quota_days', function (Blueprint $table): void {
                $table->id();
                $table->date('day')->comment('Día de Colombia; vale el último cálculo del día');
                $table->unsignedBigInteger('contract_id');
                $table->string('portal', 30);
                $table->string('product', 60);
                $table->string('label', 120);
                $table->string('cycle', 20)->comment('month, contract, simultaneous');
                $table->unsignedInteger('quantity')->comment('Contratados');
                $table->unsignedInteger('used')->nullable()->comment('null: no se sabe');
                $table->unsignedInteger('rejected')->nullable()->comment('Rechazados por el portal ese día');
                $table->unsignedInteger('pending')->nullable()->comment('Esperando publicarse o activarse');
                $table->string('source', 20)->nullable()->comment('reading, seen, registered');
                $table->timestamp('as_of')->nullable();
                $table->timestamps();
                $table->unique(['day', 'contract_id', 'product'], 'portal_quota_days_unique');
                $table->index(['portal', 'day']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_quota_days');
    }
};
