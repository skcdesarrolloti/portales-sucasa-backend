<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\PortalHighlightOrder;
use App\Models\Property;
use App\Models\PropertySyncStatus;
use App\Services\Portals\FincaraizClient;
use App\Services\Portals\FincaraizPropertyMapper;
use App\Services\Portals\ProppitClient;
use App\Services\WordPressHighlightService;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalHighlightBridgeTest extends TestCase
{
    /** Anuncios del portal simulado: listing_id => fila. */
    private array $portal = [];

    private array $sent = [];

    private array $quota = ['_DESTACADO_GOLD_' => 5, 'TURBO_X1' => 5];

    private array $patchResponse = ['ok' => true, 'status' => 200, 'data' => ['task' => ['id' => 'tarea-1', 'status' => 'READY']]];

    private array $taskResponse = ['ok' => true, 'status' => 200, 'data' => ['task' => ['id' => 'tarea-1', 'status' => 'RUNNING']]];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.wordpress' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'portals.fincaraiz.environment' => 'production', 'portals.fincaraiz.api_key' => 'llave', 'portals.fincaraiz.client_id' => 'cliente',
            'portals.fincaraiz.highlights' => ['auto' => true, 'limit' => 10, 'silver_as_turbo' => false]]);
        DB::purge('wordpress');
        $wp = Schema::connection('wordpress');
        $wp->create('wp_jet_cct_inmuebles', function (Blueprint $table): void {
            $table->integer('_ID');
            foreach (['codigo', 'estado', 'id_funcionario', 'tipo_inmueble', 'tipo_negocio', 'ciudad', 'barrio', 'direccion', 'fecha_destacado', 'destacado', 'oportunidad', 'negociable', 'marcado_destacado',
                ...array_column(WordPressHighlightService::MARKETS, 'property_column')] as $column) {
                $table->string($column)->nullable();
            }
        });
        $wp->create('wp_jet_cct_funcionarios', function (Blueprint $table): void {
            $table->string('id_empleado');
            foreach (array_keys(WordPressHighlightService::MARKETS) as $column) {
                $table->string($column)->nullable();
            }
        });
        $wp->create('wp_jet_cct_inmuebles_destacados', function (Blueprint $table): void {
            $table->increments('_ID');
            foreach (['fecha', 'id_inmueble', 'id_empleado', 'empleado', 'cct_author_id', 'cct_created', 'observacion_destacado', 'veces_destacado', 'oportunidad', 'negociable',
                ...array_column(WordPressHighlightService::MARKETS, 'history_column')] as $column) {
                $table->string($column)->nullable();
            }
        });
        $wp->create('wp_jet_cct_historial_del_inmueble', function (Blueprint $table): void {
            foreach (['fecha', 'id_inmueble', 'id_empleado', 'funcionario', 'tipo_reporte', 'observacion', 'cct_author_id', 'cct_created', 'cct_modified'] as $column) {
                $table->string($column)->nullable();
            }
        });
        $wp->create('wp_skc_destacado_solicitudes', function (Blueprint $table): void {
            $table->increments('id');
            foreach (['codigo_inmueble', 'portal', 'razon', 'oportunidad', 'negociable', 'estado', 'solicitado_por_id', 'solicitado_por_nombre', 'requested_at', 'completado_por_id', 'completado_por_nombre', 'completed_at'] as $column) {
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
        (require database_path('migrations/2026_12_21_000002_create_portal_highlight_orders_table.php'))->up();
        Integration::create(['name' => 'Fincaraíz', 'slug' => 'fincaraiz']);
        DB::connection('wordpress')->table('wp_jet_cct_funcionarios')->insert(['id_empleado' => '7', 'finca_raiz_gold' => '1', 'finca_raiz_silver' => '3']);

        $client = $this->createMock(FincaraizClient::class);
        $client->method('getClients')->willReturnCallback(fn () => ['ok' => true, 'data' => [['id' => 'cliente', 'assignable_products' => [
            ['id' => 2, 'name' => 'Destacado Gold', 'type' => 'FEATURED', 'identifier' => '_DESTACADO_GOLD_', 'remained_quota' => $this->quota['_DESTACADO_GOLD_']],
            ['id' => 9, 'name' => 'Asciende tu anuncio', 'type' => 'TURBO', 'identifier' => 'TURBO_X1', 'remained_quota' => $this->quota['TURBO_X1']],
        ]]]]);
        $client->method('getListing')->willReturnCallback(fn (string $key, string $id) => ['ok' => true, 'status' => 200, 'data' => $this->portal[$id]]);
        $client->method('updateListing')->willReturnCallback(function (string $id, array $payload): array {
            $this->sent[] = $id.' '.json_encode($payload['products']);

            return $this->patchResponse;
        });
        $client->method('getTask')->willReturnCallback(fn () => $this->taskResponse);
        $this->app->instance(FincaraizClient::class, $client);
        $mapper = $this->createMock(FincaraizPropertyMapper::class);
        $mapper->method('map')->willReturn(['errors' => [], 'payload' => ['description' => 'Casa']]);
        $this->app->instance(FincaraizPropertyMapper::class, $mapper);
    }

    private function request(string $code, string $market = 'finca_raiz_gold', string $state = 'Publico', array $listing = []): int
    {
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert(['_ID' => (int) $code, 'codigo' => $code, 'estado' => $state, 'id_funcionario' => '7']);
        PropertySyncStatus::forceCreate(['property_id' => Property::create(['code' => $code, 'title' => 'Casa'])->id, 'integration_id' => 1, 'sync_status' => 'synced', 'external_id' => 'fr-'.$code]);
        $this->portal['fr-'.$code] = $listing + ['status' => 4, 'assigned_products' => []];

        return DB::connection('wordpress')->table('wp_skc_destacado_solicitudes')->insertGetId(['codigo_inmueble' => $code, 'portal' => $market, 'estado' => 'pendiente',
            'solicitado_por_id' => '7', 'solicitado_por_nombre' => 'Ana', 'requested_at' => '2026-12-21 10:00:'.$code]);
    }

    private function state(int $id): string
    {
        return DB::connection('wordpress')->table('wp_skc_destacado_solicitudes')->where('id', $id)->value('estado');
    }

    public function test_a_request_is_only_completed_once_the_portal_shows_the_product(): void
    {
        $id = $this->request('10');
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->assertSame(['fr-10 [{"type":"FEATURED","identifier":"_DESTACADO_GOLD_"}]'], $this->sent, 'No se envía dos veces.');
        $this->assertSame('pendiente', $this->state($id));

        $this->portal['fr-10']['assigned_products'] = [['id' => 2, 'name' => 'Destacado Gold']];
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->assertSame('destacado', $this->state($id));
        $this->assertSame('Si', DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->where('codigo', '10')->value('finca_raiz_gold'));
        $this->assertSame('confirmed', PortalHighlightOrder::first()->status);
        $this->assertCount(1, $this->sent);
    }

    public function test_nothing_is_sent_without_portal_or_employee_quota_or_when_not_public(): void
    {
        $this->request('10');
        $this->request('11');
        $this->request('12', state: 'Arrendado');
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->assertCount(1, $this->sent, 'Ana solo tiene un cupo Gold: el segundo espera, aunque el primero siga sin confirmarse.');

        DB::connection('wordpress')->table('wp_jet_cct_funcionarios')->update(['finca_raiz_gold' => '9']);
        $this->quota['_DESTACADO_GOLD_'] = 0;
        $this->artisan('portals:highlights')->expectsOutputToContain('Sin cupo de Destacado Gold')->assertSuccessful();
        $this->assertCount(1, $this->sent);
    }

    public function test_dry_run_and_the_switch_send_nothing(): void
    {
        $this->request('10');
        $this->artisan('portals:highlights', ['--dry-run' => true])->expectsOutputToContain('Se activaría Destacado Gold')->assertSuccessful();
        config(['portals.fincaraiz.highlights.auto' => false]);
        $this->artisan('portals:highlights')->expectsOutputToContain('apagados')->assertSuccessful();
        $this->assertSame([], $this->sent);
        $this->assertSame(0, PortalHighlightOrder::count());
    }

    public function test_an_unclear_answer_is_reviewed_and_never_sent_again(): void
    {
        $id = $this->request('10');
        $this->patchResponse = ['ok' => false, 'status' => 502, 'data' => ['error' => 'Tiempo agotado']];
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->travel(7)->hours();
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->travel(3)->days();
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->assertCount(1, $this->sent);
        $this->assertSame('review', PortalHighlightOrder::first()->status);
        $this->assertSame('pendiente', $this->state($id));
    }

    public function test_a_clear_rejection_is_retried_the_next_day_up_to_three_times(): void
    {
        $this->request('10');
        $this->taskResponse = ['ok' => true, 'status' => 200, 'data' => ['task' => ['status' => 'ERROR', 'content' => [['status' => 'ERROR', 'error' => 'No quota']]]]];
        $this->artisan('portals:highlights');
        $this->artisan('portals:highlights');
        $this->assertSame(['failed', 'No quota'], [PortalHighlightOrder::first()->status, PortalHighlightOrder::first()->message]);
        $this->assertCount(1, $this->sent);
        for ($day = 1; $day <= 5; $day++) {
            $this->travel(25)->hours();
            $this->artisan('portals:highlights');
            $this->artisan('portals:highlights');
        }
        $this->assertCount(3, $this->sent);
    }

    public function test_an_active_product_closes_the_request_and_another_highlight_is_not_replaced(): void
    {
        $done = $this->request('10', listing: ['assigned_products' => [['identifier' => '_DESTACADO_GOLD_']]]);
        DB::connection('wordpress')->table('wp_jet_cct_funcionarios')->update(['finca_raiz_gold' => '9']);
        $other = $this->request('11', listing: ['assigned_products' => [['identifier' => '_DESTACADO_BLACK_']]]);
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->assertSame([], $this->sent);
        $this->assertSame(['destacado', 'pendiente'], [$this->state($done), $this->state($other)]);
    }

    public function test_proppit_requests_close_when_the_portal_shows_them_superboosted(): void
    {
        config(['portals.proppit.crms' => ['url' => 'https://crms.test/api', 'client_id' => 'id', 'client_secret' => 'clave', 'sync' => true], 'portals.proppit.publisher_external_id' => 'skc']);
        DB::connection('wordpress')->table('wp_jet_cct_funcionarios')->update(['proppit_promocionados' => '5']);
        $live = $this->request('10', 'proppit_promocionados');
        $waiting = $this->request('11', 'proppit_promocionados');
        foreach ([['12', now()->subDays(40)], ['13', now()->subHour()], ['14', now()->subDays(40)]] as [$code, $at]) {
            DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert(['_ID' => (int) $code, 'codigo' => $code, 'estado' => 'Publico', 'proppit_promocionado' => 'Si', 'destacado' => 'Si', 'fecha_destacado' => $at->timestamp]);
        }
        $listing = fn (string $code, string $publisher = 'skc'): array => ['referenceId' => $code, 'status' => 'published', 'boosting' => 'superboosted', 'publisher' => ['externalId' => $publisher]];
        $calls = [];
        $replies = [];
        $this->app->instance(ProppitClient::class, new ProppitClient(new Client(['handler' => HandlerStack::create(function ($request) use (&$calls, &$replies) {
            $calls[] = $request->getMethod().' '.$request->getUri()->getPath().'?'.$request->getUri()->getQuery().' '.$request->getBody();

            return Create::promiseFor(new Response($replies === [] ? 500 : 200, [], json_encode(array_shift($replies) ?? [])));
        })])));
        $mark = fn (string $code): ?string => DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->where('codigo', $code)->value('proppit_promocionado');
        $pages = [['access_token' => 'llave'],
            ['listings' => [$listing('10'), $listing('14')], 'page' => ['total' => 4]],
            ['listings' => [$listing('99'), $listing('11', 'otra')], 'page' => ['total' => 4]]];

        $replies = array_slice($pages, 0, 2); // La segunda página falla: no se toca nada.
        $this->artisan('proppit:sync-highlights')->assertFailed();
        $this->assertSame(['pendiente', 'Si'], [$this->state($live), $mark('12')]);

        $replies = $pages;
        $this->artisan('proppit:sync-highlights', ['--dry-run' => true])->expectsOutputToContain('Cerradas: 1 | Liberadas: 1 | Sin poder: 0 | En Proppit sin registrar aquí: 1.')->assertSuccessful();
        $this->assertSame('pendiente', $this->state($live));

        $replies = $pages;
        $this->artisan('proppit:sync-highlights')->expectsOutputToContain('Cerradas: 1 | Liberadas: 1 | Sin poder: 0 | En Proppit sin registrar aquí: 1.')->assertSuccessful();
        $this->assertSame(['destacado', 'pendiente'], [$this->state($live), $this->state($waiting)], 'El 11 superdestacado es de otra inmobiliaria.');
        $this->assertSame(['Si', 'No', 'Si', 'Si'], array_map($mark, ['10', '12', '13', '14']), 'El 13 se marcó hace una hora: se espera.');
        $this->assertStringContainsString('client_id=id&client_secret=clave', $calls[0]);
        $this->assertStringContainsString('boosting=superboosted&status=published&limit=100&offset=2', end($calls));
        $this->assertSame([], array_filter($calls, fn (string $call): bool => ! str_starts_with($call, 'GET ') && ! str_contains($call, '/token')), 'Solo consulta: no escribe nada en Proppit.');
        config(['portals.proppit.crms.sync' => false]);
        $this->artisan('proppit:sync-highlights')->expectsOutputToContain('Apagado');
    }

    public function test_silver_only_uses_asciende_when_it_is_allowed(): void
    {
        $this->request('10', 'finca_raiz_silver');
        $this->artisan('portals:highlights')->expectsOutputToContain('El contrato no incluye Finca Raíz · Asciende tu anuncio')->assertSuccessful();
        $this->assertSame([], $this->sent);
        config(['portals.fincaraiz.highlights.silver_as_turbo' => true]);
        $this->artisan('portals:highlights')->assertSuccessful();
        $this->assertSame(['fr-10 [{"type":"TURBO","identifier":"TURBO_X1"}]'], $this->sent);
    }
}
