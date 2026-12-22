<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Contactos y visitas de los portales, a partir de sus exportaciones oficiales. La consume la API de Reportes.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('portal_leads')) {
            Schema::create('portal_leads', function (Blueprint $table): void {
                $table->id();
                $table->string('portal', 30);
                $table->char('lead_key', 64)->unique()->comment('Evita repetir un contacto al subir dos veces el mismo periodo');
                $table->dateTime('occurred_at')->comment('Hora de Colombia, como la entrega el portal');
                $table->string('reference', 150)->nullable();
                $table->string('code', 60)->nullable()->index()->comment('Código SKC');
                $table->string('channel', 60)->nullable();
                $table->char('contact_hash', 64)->nullable()->index()->comment('Huella con clave del teléfono o el correo; el dato no se guarda');
                $table->timestamps();
                $table->index(['portal', 'occurred_at']);
            });
        }
        if (! Schema::hasTable('portal_metrics')) {
            Schema::create('portal_metrics', function (Blueprint $table): void {
                $table->id();
                $table->string('portal', 30);
                $table->char('month', 7)->comment('AAAA-MM');
                $table->unsignedBigInteger('impressions')->nullable();
                $table->unsignedBigInteger('visits')->nullable();
                $table->unsignedInteger('contacts')->nullable()->comment('Total que muestra el portal');
                $table->unsignedBigInteger('cost')->nullable()->comment('Pesos pagados en el mes');
                $table->timestamps();
                $table->unique(['portal', 'month']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_metrics');
        Schema::dropIfExists('portal_leads');
    }
};
