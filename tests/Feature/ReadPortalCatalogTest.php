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
        $this->ciencuadras(['22130-1', '22130-PP2'], ['22130-1', '22130-PP2'], ['22130-1', '22130-PP2' => 'Eliminado'], ['22130-1', '22130-PP2']);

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

    public function test_ciencuadras_counts_only_visible_listings_and_keeps_the_ones_it_could_not_check(): void
    {
        $integration = $this->integration('ciencuadras');
        $many = array_map(fn ($i) => "22130-{$i}", range(100, 119));
        $this->ciencuadras([...$many, '22130-1', '22130-P1' => 'Eliminado', '22130-P2' => 'Inactivo', '22130-3'],
            [...$many, '22130-1', '22130-P1' => 'Eliminado', '22130-3' => 'SIN RESPUESTA']);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(22, DB::table('portal_catalog_listings')->where('active', 1)->count());
        $service = app(\App\Services\Portals\CiencuadrasActiveProperties::class);
        $this->assertCount(22, $service->visibleSourceCodes());
        $this->assertNotContains('2', $service->visibleSourceCodes()->all());

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(1, (int) $this->listing('22130-3')->active);
        $this->assertSame('partial', DB::table('portal_catalog_readings')->latest('id')->value('status'));
    }

    public function test_reconcile_stops_saying_published_when_the_listing_is_not_visible(): void
    {
        config(['database.connections.wordpress' => config('database.connections.sqlite')]);
        DB::purge('wordpress');
        DB::connection('wordpress')->setPdo(DB::connection()->getPdo());
        Schema::create('wp_jet_cct_inmuebles', function (Blueprint $t) {
            $t->string('codigo'); $t->string('estado'); $t->string('cct_status')->default('publish');
        });
        foreach (['1', '2', '3'] as $code) {
            DB::table('wp_jet_cct_inmuebles')->insert(['codigo' => $code, 'estado' => 'Publico']);
        }
        $integration = $this->integration('ciencuadras');
        $this->register($integration, '1', '22130-P1');
        $this->register($integration, '2', '22130-P2');
        $this->register($integration, '3', '22130-P3');
        $rows = ['22130-P1' => 'Eliminado', '22130-PP1', '22130-P2' => 'Eliminado', '22130-P3' => 'Eliminado'];
        $this->ciencuadras($rows, $rows, ['22130-PP1', '22130-P2'], ['22130-PP1', '22130-P2']);
        $this->travel(-2)->minutes();
        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->travelBack();
        PropertySyncStatus::where('external_id', '22130-P3')->update(['last_attempt_at' => now()]);

        $this->artisan('ciencuadras:reconcile-active')->assertSuccessful();
        $state = fn (string $code) => PropertySyncStatus::whereHas('property', fn ($q) => $q->where('code', $code))->sole();
        $this->assertSame(['synced', '22130-PP1'], [$state('1')->sync_status, $state('1')->external_id]);
        $this->assertSame('error', $state('2')->sync_status);
        $this->assertSame('synced', $state('3')->sync_status, 'enviado después de la lectura: todavía no se sabe');

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->artisan('ciencuadras:reconcile-active')->assertSuccessful();
        $this->assertSame('synced', $state('2')->sync_status);
        $this->assertNull($state('2')->last_error);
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
        $client->expects($this->never())->method('deleteAd');
        $this->app->instance(ProppitClient::class, $client);

        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->artisan('portals:read-catalog')->assertSuccessful();
        $this->assertSame(1100000, (int) $this->listing('10')->rent_price);
        $this->assertSame(1, (int) $this->listing('20')->active);
        $this->assertSame(0, (int) $this->listing('30')->active);
        $this->assertSame('partial', DB::table('portal_catalog_readings')->latest('id')->value('status'));
        $this->assertSame(['1000000', '1100000'], array_values((array) DB::table('portal_catalog_changes')->where('field', 'rent_price')->first(['old_value', 'new_value'])));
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
