<?php

namespace Tests\Feature;

use App\Models\Integration;
use App\Models\PortalCredential;
use App\Models\Property;
use App\Models\PropertySyncStatus;
use App\Services\Portals\CiencuadrasClient;
use App\Services\Portals\FincaraizClient;
use App\Services\Portals\MercadoLibreClient;
use App\Services\Portals\ProppitClient;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReadPortalCatalogTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['portals.ciencuadras.environment' => 'production', 'portals.fincaraiz.environment' => 'production',
            'portals.mercadolibre.environment' => 'production', 'portals.fincaraiz.api_key' => 'k', 'portals.fincaraiz.client_id' => 'c1',
            'portals.mercadolibre.account_key' => 'cuenta', 'portals.ciencuadras.property_code_prefix' => '22130-']);
        Schema::create('integrations', function (Blueprint $t) {
            $t->id(); $t->string('name'); $t->string('slug'); $t->boolean('active')->default(true); $t->integer('order')->default(0); $t->timestamps();
        });
        Schema::create('properties', function (Blueprint $t) {
            $t->id(); $t->string('code'); $t->string('title')->nullable(); $t->timestamps(); $t->softDeletes();
        });
        Schema::create('portal_credentials', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('user_id')->nullable(); $t->unsignedBigInteger('integration_id'); $t->string('account_key')->nullable();
            $t->text('access_token')->nullable(); $t->text('refresh_token')->nullable(); $t->timestamp('access_token_expires_at')->nullable();
            $t->json('data')->nullable(); $t->timestamps();
        });
        Schema::create('property_sync_statuses', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('property_id'); $t->unsignedBigInteger('integration_id'); $t->string('environment')->default('production');
            $t->string('portal_variant')->default('default'); $t->string('sync_status'); $t->string('external_id')->nullable(); $t->string('external_url')->nullable();
            $t->json('last_response')->nullable(); $t->text('last_error')->nullable(); $t->timestamp('last_synced_at')->nullable();
            $t->timestamp('last_attempt_at')->nullable(); $t->integer('attempts')->default(0); $t->timestamps();
        });
        (require database_path('migrations/2026_12_21_000001_create_portal_catalog_reading_tables.php'))->up();
    }

    private function integration(string $slug): Integration
    {
        return Integration::create(['name' => $slug, 'slug' => $slug, 'active' => true]);
    }

    private function register(Integration $integration, string $code, string $reference, string $state = 'synced', string $variant = 'default'): void
    {
        $property = Property::create(['code' => $code, 'title' => 'Casa']);
        PropertySyncStatus::create(['property_id' => $property->id, 'integration_id' => $integration->id, 'environment' => 'production',
            'portal_variant' => $variant, 'sync_status' => $state, 'external_id' => $reference]);
    }

    private function ciencuadras(array ...$inventories): void
    {
        $client = $this->createMock(CiencuadrasClient::class);
        $client->method('login')->willReturn(['ok' => true, 'data' => []]);
        $client->method('extractToken')->willReturn('t');
        // Cada inventario: código => estado individual (o solo el código, si está activo).
        $states = array_map(fn (array $rows) => collect($rows)->mapWithKeys(fn ($v, $k) => is_int($k) ? [$v => 'Activo'] : [$k => $v])->all(), $inventories);
        $turn = -1;
        $client->method('consultAllProperties')->willReturnCallback(function () use ($states, &$turn) {
            $rows = $states[++$turn];

            return isset($rows['FALLO']) ? ['ok' => false] : ['ok' => true, 'data' => ['message' => array_map(fn ($c) => ['propertyCode' => (string) $c], array_keys($rows))]];
        });
        $client->method('consultProperties')->willReturnCallback(function (array $codes) use ($states, &$turn) {
            return collect($codes)->mapWithKeys(fn ($c) => [$c => ($states[$turn][$c] ?? '') === 'SIN RESPUESTA' ? ['ok' => true, 'data' => null] : ['ok' => true, 'data' => ['message' => isset($states[$turn][$c])
                ? [['propertyCode' => $c, 'active' => $states[$turn][$c], 'transactionTypeId' => 3, 'sellingPrice' => '400000000', 'leasingFee' => '2000000', 'administrationValue' => '300000']]
                : 'El inmueble no existe']]])->all();
        });
        foreach (['insertProperty', 'updateProperty'] as $write) {
            $client->expects($this->never())->method($write);
        }
        $this->app->instance(CiencuadrasClient::class, $client);
    }

    private function listing(string $reference): object
    {
        return DB::table('portal_catalog_listings')->where('reference', $reference)->sole();
    }

    public function test_repeating_a_reading_does_not_duplicate_and_records_removals_and_returns(): void
    {
        $this->integration('ciencuadras');
        $this->ciencuadras(['22130-1', '22130-PP2'], ['22130-1', '22130-PP2'], ['22130-1'], ['22130-1', '22130-PP2']);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(2, DB::table('portal_catalog_listings')->count());
        $this->assertSame(2, DB::table('portal_catalog_changes')->count());
        $this->assertSame(['both', 400000000, 2000000, 300000], [$this->listing('22130-PP2')->operation, (int) $this->listing('22130-PP2')->sale_price,
            (int) $this->listing('22130-PP2')->rent_price, (int) $this->listing('22130-PP2')->admin_price]);
        $this->assertSame('2', $this->listing('22130-PP2')->code);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(0, (int) $this->listing('22130-PP2')->active);
        $this->assertNotNull($this->listing('22130-PP2')->removed_at);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(1, (int) $this->listing('22130-PP2')->active);
        $this->assertNull($this->listing('22130-PP2')->removed_at);
    }

    public function test_failed_or_collapsed_readings_keep_the_last_valid_one(): void
    {
        $this->integration('ciencuadras');
        $many = array_map(fn ($i) => "22130-{$i}", range(1, 30));
        $this->ciencuadras($many, ['FALLO'], ['22130-1']);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->artisan('portals:read-catalog')->assertFailed();
        $this->artisan('portals:read-catalog')->assertFailed();
        $this->assertSame(30, DB::table('portal_catalog_listings')->where('active', 1)->count());
        $this->assertSame(['ok', 'error', 'error'], DB::table('portal_catalog_readings')->orderBy('id')->pluck('status')->all());
    }

    public function test_ciencuadras_counts_the_whole_inventory_even_when_the_individual_state_disagrees(): void
    {
        $this->integration('ciencuadras');
        $this->ciencuadras(['22130-1', '22130-P2' => 'Eliminado', '22130-P3' => 'Inactivo', '22130-4' => 'SIN RESPUESTA'], ['22130-1']);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $reading = DB::table('portal_catalog_readings')->latest('id')->first();
        $this->assertSame(['ok', 'complete', 4], [$reading->status, $reading->coverage, (int) $reading->unique_references]);
        $this->assertSame(400000000, (int) $this->listing('22130-1')->sale_price);
        $this->assertNull($this->listing('22130-P2')->sale_price, 'ese dato es del registro viejo con el mismo código');

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(1, DB::table('portal_catalog_listings')->where('active', 1)->count());
    }

    public function test_a_withdrawal_the_portal_accepts_but_does_not_apply_never_looks_withdrawn(): void
    {
        config(['database.connections.wordpress' => config('database.connections.sqlite')]);
        DB::purge('wordpress');
        DB::connection('wordpress')->setPdo(DB::connection()->getPdo());
        Schema::create('wp_jet_cct_inmuebles', function (Blueprint $t) {
            $t->string('codigo'); $t->string('estado'); $t->string('cct_status')->default('publish');
        });
        DB::table('wp_jet_cct_inmuebles')->insert([['codigo' => '1', 'estado' => 'Arrendado'], ['codigo' => '2', 'estado' => 'Publico']]);
        $integration = $this->integration('ciencuadras');
        $this->register($integration, '1', '22130-P1', 'paused');
        $this->register($integration, '2', '22130-P2');
        $still = ['22130-P1' => 'Inactivo', '22130-P2' => 'Eliminado'];
        $this->ciencuadras($still, $still, $still, ['22130-P2' => 'Eliminado'], ['FALLO' => 1]);
        $state = fn (string $code) => PropertySyncStatus::whereHas('property', fn ($q) => $q->where('code', $code))->sole();

        // Figuraba retirado, pero sigue publicado; el que está público no se toca aunque su estado individual sea viejo.
        $this->artisan('ciencuadras:reconcile-active')->assertSuccessful();
        $this->assertSame(['synced', 'synced'], [$state('1')->sync_status, $state('2')->sync_status]);

        // Con el retiro enviado, conciliar no lo devuelve a publicado: así se corta el ciclo.
        $state('1')->update(['sync_status' => 'pending', 'last_attempt_at' => now()->subHours(2), 'last_response' => ['target_action' => 'pause', 'target_status' => 'I']]);
        $this->artisan('ciencuadras:reconcile-active')->assertSuccessful();
        $this->assertSame('pending', $state('1')->sync_status);

        $this->artisan('ciencuadras:verify-pending')->assertSuccessful();
        $this->assertSame('pending', $state('1')->sync_status);
        $this->assertStringContainsString('sigue publicado: 22130-P1', $state('1')->last_error);

        $this->artisan('ciencuadras:verify-pending')->assertSuccessful();
        $this->assertSame(['paused', null], [$state('1')->sync_status, $state('1')->last_error]);

        $this->artisan('ciencuadras:reconcile-active')->assertFailed();
        $this->assertSame('synced', $state('2')->sync_status, 'sin inventario no se cambia nada');
    }

    public function test_proppit_uses_the_http_status_and_never_treats_a_server_error_as_a_removal(): void
    {
        $integration = $this->integration('proppit');
        foreach (['10', '20', '30'] as $code) {
            $this->register($integration, $code, $code, $code === '30' ? 'paused' : 'synced');
        }
        $ad = fn (int $price) => ['ok' => true, 'status' => 200, 'data' => ['operations' => [['type' => 'rent', 'price' => ['value' => $price]]], 'isBoosted' => false]];
        $client = $this->createMock(ProppitClient::class);
        $client->method('token')->willReturn(['ok' => true, 'data' => ['token' => 't']]);
        $client->method('getAds')->willReturnOnConsecutiveCalls(
            ['10' => $ad(1000000), '20' => $ad(2000000), '30' => $ad(3000000)],
            ['10' => $ad(1100000), '20' => ['ok' => true, 'status' => 500, 'data' => null], '30' => ['ok' => true, 'status' => 404, 'data' => []]],
        );
        $client->expects($this->never())->method('deleteListing');
        $this->app->instance(ProppitClient::class, $client);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(1100000, (int) $this->listing('10')->rent_price);
        $this->assertSame(1, (int) $this->listing('20')->active);
        $this->assertSame(0, (int) $this->listing('30')->active);
        $this->assertSame('partial', DB::table('portal_catalog_readings')->latest('id')->value('status'));
        $this->assertSame(['1000000', '1100000'], array_values((array) DB::table('portal_catalog_changes')->where('field', 'rent_price')->first(['old_value', 'new_value'])));
    }

    public function test_the_daily_reading_corrects_what_the_panel_wrongly_believed(): void
    {
        $integration = $this->integration('proppit');
        foreach (['10' => 'synced', '20' => 'synced', '30' => 'synced', '40' => 'paused', '50' => 'synced'] as $code => $state) {
            $this->register($integration, (string) $code, (string) $code, $state);
        }
        PropertySyncStatus::where('external_id', '50')->update(['last_attempt_at' => now()->addMinute()]);
        $id = '7ff0e6f9-1e52-4a69-b07b-45882e21b1bc';
        $ad = fn (string $status) => ['ok' => true, 'status' => 200, 'data' => ['id' => $id, 'status' => $status, 'operations' => [['type' => 'rent', 'price' => ['value' => 1]]]]];
        $client = $this->createMock(ProppitClient::class);
        $client->method('token')->willReturn(['ok' => true, 'data' => ['token' => 't']]);
        $client->method('getAds')->willReturn(['10' => $ad('published'), '20' => $ad('unpublished'),
            '30' => ['ok' => false, 'status' => 404, 'data' => ['body' => ['error' => 'Ad not found']]], '40' => $ad('published'), '50' => $ad('unpublished')]);
        $this->app->instance(ProppitClient::class, $client);
        $this->artisan('portals:read-catalog', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(4, PropertySyncStatus::where('sync_status', 'synced')->count(), 'simular no cambia nada');

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $states = PropertySyncStatus::orderBy('external_id')->get();
        $this->assertSame(['synced', 'error', 'error', 'synced', 'synced'], $states->pluck('sync_status')->all());
        $this->assertStringStartsWith('portal_hidden', $states[1]->last_error);
        $this->assertStringStartsWith('portal_missing', $states[2]->last_error);
        $this->assertStringContainsString('sigue mostrando', $states[3]->last_error);
        $this->assertSame($id, ProppitClient::listingId($states[0]->last_response), 'se guarda el id que piden las rutas nuevas');
        $this->assertSame(2, DB::table('portal_catalog_listings')->where('active', 1)->count());
    }

    public function test_fincaraiz_list_that_does_not_match_its_quota_removes_nothing(): void
    {
        $this->integration('fincaraiz');
        $row = fn ($id, $code) => ['id' => $id, 'status' => 4, 'external_code' => $code, 'offer' => 'sell', 'price' => 300000000];
        $client = $this->createMock(FincaraizClient::class);
        $client->method('getClients')->willReturn(['ok' => true, 'data' => [['id' => 'c1', 'initial_quota' => 700, 'used_quota' => 2, 'remained_quota' => 698]]]);
        $client->method('listListings')->willReturnOnConsecutiveCalls(
            ['ok' => true, 'data' => ['count' => 2, 'next' => null, 'results' => [$row('a', '1'), $row('b', '2')]]],
            ['ok' => true, 'data' => ['count' => 1, 'next' => null, 'results' => [$row('a', '1')]]],
        );
        $client->expects($this->never())->method('changeStatus');
        $this->app->instance(FincaraizClient::class, $client);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(1, (int) $this->listing('b')->active);
        $this->assertSame(['complete', 'partial'], DB::table('portal_catalog_readings')->orderBy('id')->pluck('coverage')->all());
        $this->assertSame(700, json_decode(DB::table('portal_catalog_readings')->value('quota'), true)['contracted']);
    }

    public function test_mercadolibre_keeps_one_listing_per_operation_and_dry_run_saves_nothing(): void
    {
        $integration = $this->integration('mercadolibre');
        PortalCredential::create(['integration_id' => $integration->id, 'user_id' => 1, 'account_key' => 'cuenta', 'data' => []]);
        $this->register($integration, '5', 'MCO1', variant: 'sale');
        $client = $this->createMock(MercadoLibreClient::class);
        $client->method('sellerItems')->willReturn(['ok' => true, 'data' => ['results' => ['MCO1', 'MCO9'], 'paging' => ['total' => 2]]]);
        $client->method('getItems')->willReturn(['ok' => true, 'data' => [['code' => 200, 'body' => ['id' => 'MCO1', 'price' => 400000000]], ['code' => 200, 'body' => ['id' => 'MCO9', 'price' => 5]]]]);
        $client->method('packages')->willReturn(['ok' => true, 'data' => [['id' => 'p', 'listing_details' => [['listing_type_id' => 'silver', 'available_listings' => 10, 'used_listings' => 2, 'remaining_listings' => 8]]]]]);
        $this->app->instance(MercadoLibreClient::class, $client);

        $this->artisan('portals:read-catalog', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DB::table('portal_catalog_readings')->count());
        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame('sale', $this->listing('MCO1')->operation);
        $this->assertSame(400000000, (int) $this->listing('MCO1')->sale_price);
        $this->assertNull($this->listing('MCO9')->code);
    }

    public function test_a_portal_without_connection_does_not_stop_the_others(): void
    {
        $this->integration('mercadolibre');
        $this->integration('ciencuadras');
        $this->ciencuadras(['22130-1']);

        $this->artisan('portals:read-catalog')->assertFailed();
        $this->assertSame(['ciencuadras' => 'ok', 'mercadolibre' => 'error'], DB::table('portal_catalog_readings')->orderBy('portal')->pluck('status', 'portal')->all());
    }
}
