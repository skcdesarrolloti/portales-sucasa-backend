<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ciencuadras:verify-pending --limit=25')
    ->everyMinute()
    ->withoutOverlapping(60);

Schedule::command('fincaraiz:auto-sync')
    ->everyFiveMinutes()
    ->name('fincaraiz-auto-sync-v2')
    ->withoutOverlapping(10);

Schedule::command('ciencuadras:reconcile-active --grace=30')
    ->everyTenMinutes()
    ->when(fn () => (bool) config('portals.ciencuadras.auto_sync'))
    ->withoutOverlapping();

Schedule::command('ciencuadras:auto-sync')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('proppit:auto-sync')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('portals:highlights')
    ->everyTenMinutes()
    ->when(fn () => (bool) config('portals.fincaraiz.highlights.auto'))
    ->withoutOverlapping(30);

Schedule::command('portals:tags')
    ->everyThirtyMinutes()
    ->when(fn () => (bool) config('portals.fincaraiz.tags.auto'))
    ->withoutOverlapping(30);

// Los destacados terminan solos en el portal; aquí se les quita la marca (docs/DESTACADOS.md).
Schedule::command('highlights:expire')
    ->hourly()
    ->withoutOverlapping(30);

// Cuánto se ha usado de cada contrato (docs/CONTRATOS.md).
Schedule::command('portals:contracts')
    ->hourlyAt(10)
    ->withoutOverlapping(30);

// Por qué canal llegó primero cada búsqueda (docs/RESULTADOS.md).
Schedule::command('portals:origins')
    ->dailyAt('03:10')
    ->timezone('America/Bogota')
    ->withoutOverlapping(60);

Schedule::command('proppit:sync-highlights')
    ->hourlyAt(20)
    ->when(fn () => (bool) config('portals.proppit.crms.sync'))
    ->withoutOverlapping(30);

Schedule::command('mercadolibre:sync-catalog')
    ->dailyAt('03:30')
    ->withoutOverlapping();

Schedule::command('proppit:refresh-boosted')
    ->weeklyOn(1, '04:00')
    ->withoutOverlapping();

// Lectura del catálogo de cada portal para la auditoría de Reportes (solo consulta).
Schedule::command('portals:read-catalog')
    ->dailyAt('02:30')
    ->timezone('America/Bogota')
    ->withoutOverlapping(180);
