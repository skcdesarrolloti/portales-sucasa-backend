<?php

namespace Tests\Feature;

use App\Http\Controllers\Portal\FincaraizController;
use App\Models\Integration;
use App\Models\Property;
use App\Models\PropertySyncStatus;
use App\Services\Portals\CiencuadrasClient;
use App\Services\Portals\CiencuadrasPropertyMapper;
use App\Services\Portals\PortalSyncPolicy;
use App\Services\Portals\PortalWorkQueue;
use App\Services\Portals\ProppitClient;
use App\Services\Portals\ProppitPropertyMapper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalAutomationRecoveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.wordpress' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('wordpress');
        Schema::connection('wordpress')->create('wp_jet_cct_inmuebles', function (Blueprint $table) {
            $table->string('codigo'); $table->string('estado'); $table->string('cct_status');
            $table->string('fecha_actualizacion')->nullable(); $table->string('cct_modified')->nullable();
        });
        Schema::create('integrations', function (Blueprint $table) {
            $table->id(); $table->string('name'); $table->string('slug'); $table->timestamps();
        });
        Schema::create('properties', function (Blueprint $table) {
            $table->id(); $table->string('code'); $table->string('title'); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('property_sync_statuses', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('property_id'); $table->unsignedBigInteger('integration_id');
            $table->string('environment')->default('production'); $table->string('portal_variant')->default('default');
            $table->string('sync_status'); $table->string('external_id')->nullable(); $table->string('external_url')->nullable();
            $table->json('last_response')->nullable(); $table->text('last_error')->nullable();
            $table->timestamp('last_synced_at')->nullable(); $table->timestamp('last_attempt_at')->nullable();
            $table->integer('attempts')->default(0); $table->timestamps();
        });
        Schema::create('portal_credentials', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('integration_id'); $table->timestamps();
        });
    }

    private function row(string $code, string $state, ?string $modified = null): void
    {
        DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert(['codigo' => $code, 'estado' => $state, 'cct_status' => 'publish', 'cct_modified' => $modified]);
    }

    private function track(Integration $integration, string $code, string $state, array $extra = []): PropertySyncStatus
    {
        $property = Property::firstOrCreate(['code' => $code], ['title' => 'Casa']);

        return PropertySyncStatus::create(['property_id' => $property->id, 'integration_id' => $integration->id,
            'sync_status' => $state, 'external_id' => $code] + $extra);
    }

    public function test_proppit_withdraws_first_including_listings_whose_record_was_deleted(): void
    {
        config(['portals.proppit.auto_sync' => true]);
        $integration = Integration::create(['name' => 'Proppit', 'slug' => 'proppit']);
        // Treinta reintentos delante: antes ocupaban el turno y el retiro esperaba.
        for ($i = 1; $i <= 30; $i++) {
            $this->row("a{$i}", 'Publico', '2026-01-01');
            $this->track($integration, "a{$i}", 'error', ['last_error' => 'Ad not found', 'last_attempt_at' => now()->subDays(3), 'attempts' => 1]);
        }
        $this->row('z1', 'Arrendado');
        $this->track($integration, 'z1', 'synced', ['last_response' => ['response' => ['data' => ['id' => '7ff0e6f9-1e52-4a69-b07b-45882e21b1bc']]]]);
        $this->track($integration, 'z2', 'synced'); // ya no tiene ficha en WordPress
        $client = $this->createMock(ProppitClient::class);
        $client->expects($this->once())->method('token')->willReturn(['ok' => true, 'data' => ['token' => 'test']]);
        $calls = [];
        $client->method('deleteListing')->willReturnCallback(function (string $reference, string $token, ?string $id) use (&$calls) {
            $calls[$reference] = $id;

            return ['ok' => true];
        });
        $client->expects($this->never())->method('saveListing');
        $this->app->instance(ProppitClient::class, $client);

        $this->artisan('proppit:auto-sync', ['--limit' => 2, '--dry-run' => true])->assertSuccessful();
        $this->assertSame([], $calls);
        $this->artisan('proppit:auto-sync', ['--limit' => 2])->assertSuccessful();
        ksort($calls);
        $this->assertSame(['z1' => '7ff0e6f9-1e52-4a69-b07b-45882e21b1bc', 'z2' => null], $calls);
        $this->assertSame(2, PropertySyncStatus::where('sync_status', 'paused')->count());
    }

    public function test_a_wordpress_outage_does_not_withdraw_the_whole_catalog(): void
    {
        $integration = Integration::create(['name' => 'Proppit', 'slug' => 'proppit']);
        for ($i = 1; $i <= 40; $i++) {
            $this->track($integration, (string) $i, 'synced');
        }
        $build = fn () => PortalWorkQueue::build($integration->id, 'production', collect(), fn ($row) => $row->estado === 'Publico' ? null : 'pause');
        $this->assertCount(0, $build(), 'tabla vacía');
        $this->row('1', 'Publico');
        $this->assertCount(0, $build(), 'faltan demasiadas fichas');
    }

    public function test_proppit_only_says_published_when_the_listing_is_visible(): void
    {
        config(['portals.proppit.auto_sync' => true]);
        $integration = Integration::create(['name' => 'Proppit', 'slug' => 'proppit']);
        $syncs = [];
        foreach (['visible' => 10, 'oculto' => 40, 'reciente' => 10, 'perdido' => 130, 'caido' => 130] as $code => $minutes) {
            $this->row($code, 'Publico');
            $syncs[$code] = $this->track($integration, $code, 'pending', ['attempts' => 5, 'last_attempt_at' => now()->subMinutes($minutes)]);
        }
        $body = fn (string $status) => ['ok' => true, 'status' => 200, 'data' => ['status' => $status]];
        $client = $this->createMock(ProppitClient::class);
        $client->method('token')->willReturn(['ok' => true, 'data' => ['token' => 'test']]);
        $client->method('findListing')->willReturnCallback(fn (string $code) => ['visible' => $body('published'), 'oculto' => $body('unpublished'), 'reciente' => $body('unpublished'),
            'perdido' => ['ok' => false, 'status' => 404, 'data' => ['body' => ['error' => 'Listing not found']]], 'caido' => ['ok' => false, 'status' => 500, 'data' => []]][$code]);
        $this->app->instance(ProppitClient::class, $client);
        $this->artisan('proppit:auto-sync')->assertSuccessful();

        $this->assertSame(['synced', 'error', 'pending', 'error', 'pending'], array_values(array_map(fn ($sync) => $sync->fresh()->sync_status, $syncs)));
        $this->assertStringContainsString('no lo muestra', $syncs['oculto']->fresh()->last_error);
    }

    public function test_a_proppit_listing_that_recovers_from_an_error_is_checked_before_it_counts_as_published(): void
    {
        config(['portals.proppit.auto_sync' => true]);
        $integration = Integration::create(['name' => 'Proppit', 'slug' => 'proppit']);
        $sent = [];
        foreach (['editado' => ['synced', null], 'oculto' => ['error', 'portal_hidden: x'], 'fallido' => ['error', 'Ad not found']] as $code => [$state, $error]) {
            $this->row($code, 'Publico', '2026-06-01 10:00:00');
            $this->track($integration, $code, $state, ['last_error' => $error, 'attempts' => 1, 'last_synced_at' => '2026-01-01', 'last_attempt_at' => '2026-01-01']);
        }
        Schema::table('properties', function (Blueprint $table) {
            $table->string('status')->nullable(); $table->timestamp('published_at')->nullable();
        });
        $mapper = $this->createMock(ProppitPropertyMapper::class);
        $mapper->method('fromCode')->willReturnCallback(fn (string $code) => ['property' => Property::where('code', $code)->sole(), 'errors' => [],
            'payload' => ['referenceId' => $code, 'isBoosted' => true], 'source' => []]);
        $client = $this->createMock(ProppitClient::class);
        $client->method('token')->willReturn(['ok' => true, 'data' => ['token' => 'test']]);
        $client->method('saveListing')->willReturnCallback(function (array $payload) use (&$sent) {
            $sent[$payload['referenceId']] = $payload['isBoosted'];

            return ['ok' => true, 'status' => 200, 'created' => false];
        });
        $this->app->instance(ProppitPropertyMapper::class, $mapper);
        $this->app->instance(ProppitClient::class, $client);
        $this->artisan('proppit:auto-sync')->assertSuccessful();

        $this->assertSame(['editado' => 'synced', 'fallido' => 'pending', 'oculto' => 'pending'],
            PropertySyncStatus::orderBy('external_id')->pluck('sync_status', 'external_id')->all());
        ksort($sent);
        $this->assertSame(['editado' => true, 'fallido' => true, 'oculto' => false], $sent);
    }

    public function test_ciencuadras_duplicates_are_listed_with_the_copy_to_keep(): void
    {
        config(['portals.ciencuadras.environment' => 'production']);
        $integration = Integration::create(['name' => 'Ciencuadras', 'slug' => 'ciencuadras']);
        $this->track($integration, '10', 'synced')->update(['external_id' => '22130-PP10']);
        $this->track($integration, '20', 'synced')->update(['external_id' => '22130-PP20']);
        $this->track($integration, '30', 'synced')->update(['external_id' => '22130-30']);
        $client = $this->createMock(CiencuadrasClient::class);
        $client->method('login')->willReturn(['ok' => true, 'data' => []]);
        $client->method('extractToken')->willReturn('test');
        $client->method('consultAllProperties')->willReturn(['ok' => true, 'data' => ['message' => array_map(fn ($code) => ['propertyCode' => $code],
            ['22130-P10', '22130-PP10', '22130-PP20', '22130-PP20', '22130-30'])]]);
        $this->app->instance(CiencuadrasClient::class, $client);
        $file = tempnam(sys_get_temp_dir(), 'dup');
        $this->artisan('ciencuadras:duplicates', ['--output' => $file])->assertSuccessful()
            ->expectsOutputToContain('Inmuebles repetidos: 2. Anuncios que sobran: 2.');
        // Con el mismo código en los dos anuncios no se puede saber cuál sobra: lo decide una persona.
        $this->assertSame(['inmueble;codigo_ciencuadras;accion', '10;22130-P10;desactivar', '10;22130-PP10;conservar',
            '20;22130-PP20;revisar', '20;22130-PP20;revisar'], explode("\n", trim(str_replace("\xEF\xBB\xBF", '', file_get_contents($file)))));
        unlink($file);
    }

    public function test_ciencuadras_creates_a_listing_whose_first_publication_failed(): void
    {
        config(['portals.ciencuadras.environment' => 'production', 'portals.ciencuadras.auto_sync' => true]);
        $integration = Integration::create(['name' => 'Ciencuadras', 'slug' => 'ciencuadras']);
        $sent = [];
        foreach (['10', '20', '30'] as $code) {
            $this->row($code, 'Publico', '2026-01-01');
            $this->track($integration, $code, 'error', ['last_error' => 'El inmueble que desea actualizar no existe', 'last_attempt_at' => now()->subDays(2), 'attempts' => 3]);
        }
        $client = $this->createMock(CiencuadrasClient::class);
        $client->method('login')->willReturn(['ok' => true, 'data' => []]);
        $client->method('extractToken')->willReturn('test');
        $client->method('consultAllProperties')->willReturn(['ok' => true, 'data' => ['message' => [['propertyCode' => '22130-P20']]]]);
        // El 10 no existe; el 30 no se pudo consultar, así que no se crea por si acaso.
        $client->method('consultProperties')->willReturnCallback(fn (array $codes) => collect($codes)->mapWithKeys(fn ($code) => [$code => str_ends_with($code, '-30')
            ? ['ok' => false, 'data' => null] : ['ok' => true, 'data' => ['message' => 'El inmueble que esta buscando no existe']]])->all());
        $client->method('insertProperty')->willReturnCallback(function (array $payload) use (&$sent) { $sent[] = 'crear '.$payload['propertyCode']; return ['ok' => false, 'data' => []]; });
        $client->method('updateProperty')->willReturnCallback(function (array $payload) use (&$sent) { $sent[] = 'actualizar '.$payload['propertyCode']; return ['ok' => false, 'data' => []]; });
        $client->method('consultProperty')->willReturn(['ok' => true, 'data' => ['message' => 'El inmueble que esta buscando no existe']]);
        $this->app->instance(CiencuadrasClient::class, $client);
        $mapper = $this->createMock(CiencuadrasPropertyMapper::class);
        $mapper->method('fromCode')->willReturnCallback(fn (string $code) => ['property' => Property::where('code', $code)->first(), 'payload' => ['propertyCode' => $code], 'errors' => [], 'source' => []]);
        $this->app->instance(CiencuadrasPropertyMapper::class, $mapper);

        $this->artisan('ciencuadras:auto-sync', ['--code' => ['10', '20', '30']])->run();
        sort($sent);
        $this->assertSame(['actualizar 30', 'actualizar P20', 'crear 10'], $sent);
    }

    public function test_a_failing_fincaraiz_withdrawal_waits_an_hour_and_is_recorded(): void
    {
        config(['portals.fincaraiz.auto_sync' => true, 'portals.fincaraiz.environment' => 'production']);
        $integration = Integration::create(['name' => 'Fincaraíz', 'slug' => 'fincaraiz']);
        $this->row('1', 'Vendido');
        $sync = $this->track($integration, '1', 'synced');
        $controller = $this->createMock(FincaraizController::class);
        $controller->expects($this->exactly(2))->method('pause')->willThrowException(new \RuntimeException('sin conexión'));
        $this->app->instance(FincaraizController::class, $controller);
        $this->artisan('fincaraiz:auto-sync')->assertFailed();
        $this->assertSame(['error', 'sin conexión'], [$sync->fresh()->sync_status, $sync->fresh()->last_error]);
        $this->artisan('fincaraiz:auto-sync')->assertSuccessful();
        $this->travel(61)->minutes();
        $this->artisan('fincaraiz:auto-sync')->assertFailed();
    }

    public function test_a_listing_deleted_in_fincaraiz_counts_as_withdrawn_or_is_created_again(): void
    {
        config(['portals.fincaraiz.environment' => 'production']);
        $integration = Integration::create(['name' => 'Fincaraíz', 'slug' => 'fincaraiz']);
        $apply = new \ReflectionMethod(FincaraizController::class, 'applyTaskResult');
        $controller = $this->app->make(FincaraizController::class);
        $task = ['task' => ['id' => 't', 'status' => 'ERROR', 'messages' => ['listings' => [['error' => ['description' => 'Property is deleted', 'status_code' => 404]]]]]];
        foreach (['pause' => 'paused', 'update' => 'error'] as $action => $expected) {
            $sync = $this->track($integration, $action, 'pending', ['attempts' => 4000, 'last_response' => ['action' => $action]]);
            $apply->invoke($controller, $sync->property, $task, $sync);
            $fresh = $sync->fresh();
            $this->assertSame([$expected, null, 0], [$fresh->sync_status, $fresh->external_id, $fresh->attempts]);
        }
        $this->travel(31)->minutes();
        $this->assertTrue(PortalSyncPolicy::retryError((object) [], $fresh));
    }

    public function test_fincaraiz_pending_queue_cannot_consume_the_whole_run(): void
    {
        config(['portals.fincaraiz.auto_sync' => true, 'portals.fincaraiz.environment' => 'production']);
        $integration = Integration::create(['name' => 'Fincaraíz', 'slug' => 'fincaraiz']);
        for ($i = 1; $i <= 24; $i++) {
            $property = Property::create(['code' => 'pending-'.$i, 'title' => 'Casa']);
            PropertySyncStatus::create(['property_id' => $property->id, 'integration_id' => $integration->id,
                'sync_status' => 'pending', 'last_response' => ['task_id' => 'old-'.$i]]);
        }
        for ($i = 1; $i <= 20; $i++) {
            DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->insert([
                'codigo' => (string) $i, 'estado' => 'Publico', 'cct_status' => 'publish',
            ]);
        }
        $controller = $this->createMock(FincaraizController::class);
        $controller->expects($this->exactly(10))->method('verify')->willReturn(response()->json(['Datos' => ['ok' => true]]));
        $controller->expects($this->exactly(10))->method('publish')->willReturn(response()->json(['Datos' => ['ok' => true]]));
        $this->app->instance(FincaraizController::class, $controller);
        $this->artisan('fincaraiz:auto-sync', ['--limit' => 20])->assertSuccessful();
    }
}
