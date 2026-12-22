<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Etiquetas que el sistema pone en Finca Raíz (portals:tags). Una por inmueble y mes del plan.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('portal_tag_orders')) {
            return;
        }
        Schema::create('portal_tag_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 60);
            $table->string('period', 10)->comment('Día en que se renovaron los cupos del mes');
            $table->string('tag', 10)->comment('1 Oportunidad, 2 Bajó de precio, 3 Negociable, 4 Remodelado');
            $table->string('listing_id', 150)->nullable();
            $table->string('status', 20)->comment('sending, sent, confirmed, failed, review');
            $table->string('task_id', 100)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('message', 500)->nullable();
            $table->timestamp('sent_at')->nullable()->comment('Vacío si ya la tenía en el portal');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->unique(['code', 'period']);
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_tag_orders');
    }
};
