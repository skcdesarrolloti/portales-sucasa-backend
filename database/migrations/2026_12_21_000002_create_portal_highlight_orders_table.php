<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Destacados pedidos en el dashboard comercial que el sistema activa en el portal (portals:highlights).
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('portal_highlight_orders')) {
            return;
        }
        Schema::create('portal_highlight_orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('request_id')->unique()->comment('wp_skc_destacado_solicitudes.id');
            $table->string('code', 60)->index();
            $table->string('market', 64);
            $table->string('employee_id', 64)->nullable();
            $table->string('listing_id', 150)->nullable();
            $table->string('product_type', 30)->nullable();
            $table->string('product_identifier', 60)->nullable();
            $table->string('status', 20)->comment('sending, sent, confirmed, failed, review');
            $table->string('task_id', 100)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('message', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portal_highlight_orders');
    }
};
