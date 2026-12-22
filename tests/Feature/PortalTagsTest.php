<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\PortalTagOrder;
use App\Models\Property;
use App\Models\PropertySyncStatus;
use App\Services\Portals\FincaraizClient;
use App\Services\Portals\FincaraizPropertyMapper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalTagsTest extends TestCase
{
    /** Anuncios del portal simulado: listing_id => fila. */
    private array $portal = [];

    private array $sent = [];

    private ?int $quota = 31;

    private array $patchResponse = ['ok' => true, 'status' => 202, 'data' => ['task' => ['id' => 'tarea']]];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00', 'America/Bogota'));
        config(['database.connections.wordpress' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'portals.fincaraiz.environment' => 'production', 'portals.fincaraiz.api_key' => 'llave', 'portals.fincaraiz.client_id' => 'cliente',
            'portals.fincaraiz.tags' => ['auto' => true, 'limit' => 10]]);
        DB::purge('wordpress');
        Schema::connection('wordpress')->create('wp_jet_cct_inmuebles', function (Blueprint $table): void {
            foreach (['codigo', 'estado', 'oportunidad', 'negociable', 'finca_raiz_gold', 'finca_raiz_black', 'fecha_actualizacion'] as $column) {
                $table->string($column)->nullable();
            }
        });
        Schema::create('integrations', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('slug'); $table->timestamps();
        });
        Schema::create('properties', function (Blueprint $table): void {
            $table->id(); $table->string('code'); $table->string('title'); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('property_sync_statuses', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('property_id'); $table->unsignedBigInteger('integration_id');
            $table->string('environment')->default('production'); $table->string('portal_variant')->default('default');
            $table->string('sync_status'); $table->string('external_id')->nullable(); $table->timestamps();
        });
        Schema::create('portal_credentials', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('integration_id'); $table->timestamps();
        });
        (require database_path('migrations/2026_12_22_000002_create_portal_tag_orders_table.php'))->up();
        Integration::create(['name' => 'Fincaraíz', 'slug' => 'fincaraiz']);

        $client = $this->createMock(FincaraizClient::class);
        $client->method('getClients')->willReturnCallback(fn () => ['ok' => true, 'data' => [['id' => 'cliente', 'assignable_products' => $this->quota === null ? [] : [
            ['id' => 1, 'name' => 'Oportunidad', 'type' => 'CUSTOM_TAG', 'identifier' => '1', 'remained_quota' => $this->quota],
            ['id' => 3, 'name' => 'Negociable', 'type' => 'CUSTOM_TAG', 'identifier' => '3', 'remained_quota' => $this->quota],
        ]]]]);
        $client->method('getListing')->willReturnCallback(fn (string $key, string $id) => ['ok' => true, 'status' => 200, 'data' => $this->portal[$id]]);
        $client->method('updateListing')->willReturnCallback(function (string $id, array $payload): array {
            $this->sent[] = $id.' '.json_encode($payload['products']);

            return $this->patchResponse;
        });
        $client->method('getTask')->willReturn(['ok' => true, 'data' => ['task' => ['status' => 'PENDING']]]);
        $this->app->instance(FincaraizClient::class, $client);
        $mapper = $this->createMock(FincaraizPropertyMapper::class);
        $mapper->method('map')->willReturn(['errors' => [], 'payload' => ['description' => 'Casa']]);
        $this->app->instance(FincaraizPropertyMapper::class, $mapper);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function property(string $code, array $row, array $products = [], string $state = 'Publico', string $sync = 'synced'): void
    {
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert($row + ['codigo' => $code, 'estado' => $state, 'fecha_actualizacion' => '100']);
        PropertySyncStatus::forceCreate(['property_id' => Property::create(['code' => $code, 'title' => 'Casa'])->id, 'integration_id' => 1, 'sync_status' => $sync, 'external_id' => 'fr-'.$code]);
        $this->portal['fr-'.$code] = ['status' => 4, 'assigned_products' => $products];
    }

    public function test_one_goes_first_and_the_rest_wait_until_the_portal_shows_it(): void
    {
        $this->property('10', ['oportunidad' => 'Si', 'negociable' => 'Si', 'fecha_actualizacion' => '200']);
        $this->property('11', ['oportunidad' => 'No', 'negociable' => 'Si']);
        $this->property('12', ['oportunidad' => 'Si', 'finca_raiz_gold' => 'Si'], [['type' => 'FEATURED', 'identifier' => '_DESTACADO_GOLD_']]);
        $this->property('13', ['oportunidad' => 'No', 'negociable' => 'No']);
        $this->property('14', ['oportunidad' => 'Si'], state: 'Arrendado');
        $this->property('15', ['oportunidad' => 'Si'], sync: 'error');

        $this->artisan('portals:tags', ['--dry-run' => true])->expectsOutputToContain('Enviada: 3')->assertSuccessful();
        $this->assertSame([[], 0], [$this->sent, PortalTagOrder::count()], 'La prueba no envía ni guarda.');

        $this->artisan('portals:tags')->assertSuccessful();
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertSame(['fr-12 [{"type":"CUSTOM_TAG","identifier":"1"}]'], $this->sent, 'Solo la de prueba, y el destacado va primero.');

        $this->portal['fr-12']['assigned_products'][] = ['type' => 'CUSTOM_TAG', 'identifier' => '1'];
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertSame(['fr-10 [{"type":"CUSTOM_TAG","identifier":"1"}]', 'fr-11 [{"type":"CUSTOM_TAG","identifier":"3"}]'], array_slice($this->sent, 1));
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertCount(3, $this->sent, 'No se repite en el mismo mes.');
        $this->assertSame('2026-11-29', PortalTagOrder::first()->period);
    }

    public function test_an_existing_tag_or_another_product_with_the_same_number_is_not_confused(): void
    {
        PortalTagOrder::create(['code' => '99', 'period' => '2026-10-29', 'tag' => '1', 'status' => 'confirmed', 'sent_at' => now()->subMonth()]);
        $this->property('10', ['oportunidad' => 'Si'], [['type' => 'CUSTOM_TAG', 'identifier' => '4']]);
        $this->property('11', ['oportunidad' => 'Si'], [['type' => 'TURBO', 'identifier' => '1']]);
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertSame(['fr-11 [{"type":"CUSTOM_TAG","identifier":"1"}]'], $this->sent);
        $this->assertNull(PortalTagOrder::firstWhere('code', '10')->sent_at, 'La que ya estaba no la puso el sistema.');
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertSame('sent', PortalTagOrder::firstWhere('code', '11')->status, 'El 1 de otro producto no es la etiqueta.');

        // Mes nuevo del plan: si ya no la muestra, se puede volver a poner.
        Carbon::setTestNow(Carbon::parse('2026-12-30 12:00', 'America/Bogota'));
        $this->portal['fr-10']['assigned_products'] = [];
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertContains('fr-10 [{"type":"CUSTOM_TAG","identifier":"1"}]', $this->sent);
    }

    public function test_the_last_ones_are_confirmed_when_the_portal_stops_listing_the_product(): void
    {
        PortalTagOrder::create(['code' => '10', 'period' => '2026-11-29', 'tag' => '1', 'listing_id' => 'fr-10', 'status' => 'sent', 'sent_at' => now()]);
        $this->property('10', ['oportunidad' => 'Si'], [['type' => 'CUSTOM_TAG', 'identifier' => '1']]);
        $this->property('11', ['oportunidad' => 'Si']);
        $this->quota = null;
        $this->artisan('portals:tags')->expectsOutputToContain('Sin cupo')->assertSuccessful();
        $this->assertSame('confirmed', PortalTagOrder::firstWhere('code', '10')->status);
        $this->assertSame([], $this->sent);
    }

    public function test_without_quota_or_when_off_nothing_is_sent_and_a_rejection_is_not_insisted(): void
    {
        $this->property('10', ['oportunidad' => 'Si']);
        $this->quota = 0;
        $this->artisan('portals:tags')->expectsOutputToContain('Sin cupo este mes')->assertSuccessful();
        config(['portals.fincaraiz.tags.auto' => false]);
        $this->quota = 5;
        $this->artisan('portals:tags')->expectsOutputToContain('apagadas')->assertSuccessful();
        $this->assertSame([], $this->sent);

        config(['portals.fincaraiz.tags.auto' => true]);
        $this->patchResponse = ['ok' => false, 'status' => 422, 'data' => ['error' => 'No quota']];
        $this->artisan('portals:tags')->assertSuccessful();
        $this->artisan('portals:tags')->assertSuccessful();
        $this->assertCount(1, $this->sent);
        $this->assertSame(['failed', 'No quota'], [PortalTagOrder::first()->status, PortalTagOrder::first()->message]);
    }
}
