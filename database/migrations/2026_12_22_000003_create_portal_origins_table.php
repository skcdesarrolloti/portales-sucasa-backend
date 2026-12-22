<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Por qué canal llegó primero cada búsqueda de arriendo o venta. La calcula portals:origins y la consume Reportes. Sin datos personales.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('portal_origins')) {
            return;
        }
        Schema::create('portal_origins', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('ticket_id')->unique()->comment('wp_jet_cct_tickets._ID');
            $table->string('topic', 20);
            $table->string('ticket_channel', 60)->nullable()->comment('Medio que quedó en la tarea; no se cambia');
            $table->string('first_channel', 60)->nullable();
            $table->date('first_on')->nullable();
            $table->boolean('first_has_time')->default(false);
            $table->json('assisting')->nullable()->comment('Otros canales de la misma búsqueda, sin repetir');
            $table->string('status', 20)->comment('confirmed, ambiguous o pending');
            $table->string('reason', 30)->nullable()->comment('same_day, identity, no_events');
            $table->unsignedSmallInteger('calls')->default(0);
            $table->unsignedSmallInteger('leads')->default(0)->comment('Contactos cargados de los archivos de cada portal');
            $table->unsignedSmallInteger('rule_version');
            $table->json('previous')->nullable()->comment('Resultado anterior, si cambió al llegar un dato tarde');
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
            $table->index(['topic', 'first_channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_origins');
    }
};
