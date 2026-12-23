<?php

namespace Tests\Feature;

use App\Services\Portals\PortalContracts;
use App\Services\WordPressHighlightService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PortalContractsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00', 'America/Bogota'));
        config(['database.connections.wordpress' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('wordpress');
        Schema::connection('wordpress')->create('wp_jet_cct_inmuebles', function (Blueprint $table): void {
            foreach (['codigo', 'estado', ...array_column(WordPressHighlightService::MARKETS, 'property_column')] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::connection('wordpress')->create('wp_skc_destacado_solicitudes', function (Blueprint $table): void {
            $table->id(); $table->string('codigo_inmueble'); $table->string('portal'); $table->string('estado'); $table->string('solicitado_por_id')->nullable();
        });
        Schema::connection('wordpress')->create('wp_jet_cct_inmuebles_destacados', function (Blueprint $table): void {
            $table->integer('fecha');
            foreach (array_column(WordPressHighlightService::MARKETS, 'history_column') as $column) {
                $table->string($column)->nullable();
            }
        });
        (require database_path('migrations/2026_12_22_000001_create_portal_contracts_table.php'))->up();
        Schema::create('portal_catalog_readings', function (Blueprint $table): void {
            $table->id(); $table->string('portal'); $table->string('environment'); $table->string('status'); $table->integer('listings')->nullable();
            $table->text('quota')->nullable(); $table->timestamp('finished_at')->nullable();
        });
        Schema::create('portal_catalog_listings', function (Blueprint $table): void {
            $table->id(); $table->string('portal'); $table->string('environment'); $table->boolean('active'); $table->boolean('boosted')->nullable();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function activated(string $column, string $date): void
    {
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles_destacados')->insert(['fecha' => Carbon::parse($date, 'America/Bogota')->timestamp, $column => 'Si']);
    }

    private function contract(string $portal, array $items, array $extra = []): array
    {
        return $extra + ['portal' => $portal, 'name' => 'Plan', 'billing' => 'total', 'items' => $items];
    }

    public function test_used_comes_from_the_reading_or_from_what_was_seen_plus_what_was_registered_later(): void
    {
        $contracts = app(PortalContracts::class);
        DB::table('portal_catalog_readings')->insert(['portal' => 'fincaraiz', 'environment' => 'production', 'status' => 'ok', 'listings' => 700,
            'quota' => json_encode(['contracted' => 700, 'used' => 700, 'remaining' => 0, 'products' => [
                ['name' => 'Asciende tu anuncio', 'type' => 'TURBO', 'identifier' => 'TURBO_X1', 'remaining' => 20],
                ['name' => 'Destacado Gold', 'type' => 'FEATURED', 'identifier' => '_DESTACADO_GOLD_', 'remaining' => 22],
                ['name' => 'Oportunidad', 'type' => 'CUSTOM_TAG', 'identifier' => '1', 'remaining' => 31], ['name' => 'Negociable', 'type' => 'CUSTOM_TAG', 'identifier' => '3', 'remaining' => 31],
            ]]), 'finished_at' => Carbon::parse('2026-12-22 02:30', 'America/Bogota')->utc()]);
        $this->activated('finca_raiz_gold', '2026-12-20 10:00'); // Ya la contó la lectura.
        $this->activated('finca_raiz_gold', '2026-12-22 10:00');
        $this->activated('finca_raiz_black', '2026-11-28 10:00'); // Mes anterior del plan.
        $this->activated('finca_raiz_black', '2026-12-01 10:00');
        $row = $contracts->save($this->contract('fincaraiz', [
            ['product' => 'avisos', 'quantity' => 700, 'cycle' => 'simultaneous'],
            ['product' => 'finca_raiz_silver', 'quantity' => 56, 'cycle' => 'month'],
            ['product' => 'finca_raiz_gold', 'quantity' => 28, 'cycle' => 'month'],
            ['product' => 'finca_raiz_black', 'quantity' => 28, 'cycle' => 'month'],
            ['product' => 'finca_raiz_etiquetas', 'quantity' => 35, 'cycle' => 'month'],
        ], ['cost' => 1140000, 'billing' => 'month']), 'Roy');
        $usage = collect($row['usage'])->keyBy('product');
        $this->assertSame([700, 'reading', 100.0], [$usage['avisos']['used'], $usage['avisos']['source'], (float) $usage['avisos']['percent']]);
        $this->assertSame([36, 7, 1], [$usage['finca_raiz_silver']['used'], $usage['finca_raiz_gold']['used'], $usage['finca_raiz_black']['used']]);
        $this->assertSame([4, 'reading', '2026-12-29'], [$usage['finca_raiz_etiquetas']['used'], $usage['finca_raiz_etiquetas']['source'], $usage['finca_raiz_etiquetas']['renews_on']]);
        $this->assertSame(['reading', 'registered', '2026-12-29'], [$usage['finca_raiz_gold']['source'], $usage['finca_raiz_black']['source'], $usage['finca_raiz_gold']['renews_on']]);
        $this->assertGreaterThan(20, $usage['finca_raiz_black']['unused_projection'], 'A ese ritmo casi todo el Black se pierde.');
        $this->assertSame([1140000, 'open', null], [$row['monthly_cost'], $row['status'], $row['days_left']]);

        // Ciencuadras no informa: lo visto en su web más lo registrado después, en toda la vigencia.
        $this->activated('ciencuadras_destacados', '2026-12-22 08:00');
        $row = $contracts->save($this->contract('ciencuadras', [['product' => 'ciencuadras_destacados', 'quantity' => 180, 'cycle' => 'contract', 'used' => 77]],
            ['starts_on' => '2026-11-04', 'ends_on' => '2027-02-04', 'cost' => 3000000]), 'Roy');
        $this->assertSame([77, 'seen'], [$row['usage'][0]['used'], $row['usage'][0]['source']]);
        $this->assertSame([44, 'active', 1000000], [$row['days_left'], $row['status'], $row['monthly_cost']]);
        $this->activated('ciencuadras_destacados', '2026-12-22 13:00');
        Carbon::setTestNow(Carbon::parse('2026-12-22 14:00', 'America/Bogota'));
        $again = $contracts->save($this->contract('ciencuadras', [['product' => 'ciencuadras_destacados', 'quantity' => 180, 'cycle' => 'contract', 'used' => 77]],
            ['starts_on' => '2026-11-04', 'ends_on' => '2027-02-04', 'evidence' => 'Mi zona privada']), 'Roy', $row['id']);
        $this->assertSame(78, $again['usage'][0]['used'], 'Guardar otra cosa no cambia la hora de lo visto.');
        $this->assertNull($again['monthly_cost']);
    }

    public function test_simultaneous_products_count_what_is_active_and_unknown_is_not_zero(): void
    {
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert([
            ['codigo' => '1', 'estado' => 'Publico', 'proppit_promocionado' => 'Si'], ['codigo' => '1', 'estado' => 'Publico', 'proppit_promocionado' => 'Si'],
            ['codigo' => '2', 'estado' => 'Arrendado', 'proppit_promocionado' => 'Si'],
            ['codigo' => '3', 'estado' => 'Publico', 'proppit_promocionado' => 'No'],
        ]);
        DB::connection('wordpress')->table('wp_skc_destacado_solicitudes')->insert(['codigo_inmueble' => '3', 'portal' => 'proppit_promocionados', 'estado' => 'por_retirar']);
        $contracts = app(PortalContracts::class);
        $row = $contracts->save($this->contract('proppit', [
            ['product' => 'proppit_promocionados', 'quantity' => 200, 'cycle' => 'simultaneous'], ['product' => 'proppit_destacadas', 'quantity' => 800, 'cycle' => 'simultaneous'],
        ], ['starts_on' => '2026-01-10', 'ends_on' => '2026-12-30']), 'Roy');
        $this->assertSame([2, null, null], [$row['usage'][0]['used'], $row['usage'][1]['used'], $row['usage'][1]['percent']]);
        $this->assertSame('expiring', $row['status']);
        $this->assertTrue($contracts->archive($row['id'], 'Roy'));
        $this->assertSame([], $contracts->list());
        $this->assertSame(1, DB::table('portal_contracts')->count(), 'Quitarlo no lo borra.');
        $this->artisan('portals:contracts')->expectsOutputToContain('Contratos calculados: 0')->assertSuccessful();
    }

    public function test_each_day_keeps_its_own_photo(): void
    {
        (require database_path('migrations/2026_12_22_000004_create_portal_quota_days_table.php'))->up();
        $contracts = app(PortalContracts::class);
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert([['codigo' => '1', 'estado' => 'Publico', 'proppit_promocionado' => 'Si'], ['codigo' => '2', 'estado' => 'Publico', 'proppit_promocionado' => 'No']]);
        DB::connection('wordpress')->table('wp_skc_destacado_solicitudes')->insert(['codigo_inmueble' => '2', 'portal' => 'proppit_promocionados', 'estado' => 'pendiente']);
        $row = $contracts->save($this->contract('proppit', [['product' => 'proppit_promocionados', 'quantity' => 200, 'cycle' => 'simultaneous'], ['product' => 'proppit_destacadas', 'quantity' => 800, 'cycle' => 'simultaneous']],
            ['starts_on' => '2026-01-10', 'ends_on' => '2026-12-23']), 'Roy');
        $contracts->refresh();
        $photo = fn (string $day): array => DB::table('portal_quota_days')->whereDate('day', $day)->orderBy('product')->get()->map(fn ($r): array => [$r->product, $r->quantity, $r->used, $r->rejected, $r->pending])->all();
        $this->assertSame([['proppit_destacadas', 800, null, null, null], ['proppit_promocionados', 200, 1, null, 1]], $photo('2026-12-22'), 'Una por producto, aunque se calcule cada hora; lo que no se sabe no es cero.');

        Carbon::setTestNow(Carbon::parse('2026-12-23 23:30', 'America/Bogota'));
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->update(['proppit_promocionado' => 'Si']);
        $contracts->save($this->contract('proppit', [['product' => 'proppit_promocionados', 'quantity' => 250, 'cycle' => 'simultaneous']], ['starts_on' => '2026-01-10', 'ends_on' => '2026-12-23']), 'Roy', $row['id']);
        $this->assertSame([['proppit_promocionados', 250, 2, null, 1]], $photo('2026-12-23'));
        $this->assertCount(2, $photo('2026-12-22'), 'Cambiar el contrato no reescribe los días anteriores.');

        Carbon::setTestNow(Carbon::parse('2026-12-24 08:00', 'America/Bogota'));
        $contracts->refresh();
        $this->assertSame([], $photo('2026-12-24'), 'Vencido, ya no se cuenta.');
    }

    public function test_a_product_must_belong_to_the_portal(): void
    {
        $this->expectException(ValidationException::class);
        app(PortalContracts::class)->save($this->contract('proppit', [['product' => 'finca_raiz_gold', 'quantity' => 1, 'cycle' => 'month']]), 'Roy');
    }

    public function test_contracts_are_only_for_highlight_administrators(): void
    {
        foreach (app('router')->getRoutes() as $route) {
            if (str_contains($route->uri(), 'contracts')) {
                $this->assertContains('highlight-admin', $route->gatherMiddleware(), $route->uri());
                $seen = true;
            }
        }
        $this->assertTrue($seen ?? false);
    }
}
