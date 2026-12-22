<?php

namespace Tests\Unit;

use App\Console\Commands\AutoSyncCiencuadras;
use App\Console\Commands\AutoSyncFincaraiz;
use App\Console\Commands\AutoSyncProppit;
use App\Models\Integration;
use App\Models\PortalCredential;
use App\Models\PropertySyncStatus;
use App\Services\PortalCatalogAuditService;
use App\Services\Portals\CiencuadrasActiveProperties;
use App\Services\Portals\CiencuadrasClient;
use App\Services\Portals\CiencuadrasOperationState;
use App\Services\Portals\FincaraizClient;
use App\Services\Portals\MercadoLibreClient;
use App\Services\Portals\PortalSyncPolicy;
use App\Services\Portals\ProppitClient;
use App\Services\WordPressPropertyRepository;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Collection;
use Mockery;
use ReflectionMethod;
use Tests\TestCase;

class PortalSyncRegressionTest extends TestCase
{
    public function test_all_portals_detect_the_latest_source_change_and_retire_errors(): void
    {
        $public = (object) ['estado' => 'Publico', 'fecha_actualizacion' => '2026-01-01', 'cct_modified' => '2026-10-27'];
        $sync = new PropertySyncStatus(['sync_status' => 'synced', 'external_id' => '123', 'last_synced_at' => '2026-10-20']);
        foreach ([new AutoSyncCiencuadras(), new AutoSyncFincaraiz(), new AutoSyncProppit()] as $command) {
            $decision = (new ReflectionMethod($command, 'decision'))->invoke($command, $public, $sync);
            $this->assertSame('update', is_array($decision) ? $decision[0] : $decision);
            $failed = new PropertySyncStatus(['sync_status' => 'error', 'external_id' => '123']);
            $decision = (new ReflectionMethod($command, 'decision'))->invoke($command, (object) ['estado' => 'Arrendado'], $failed);
            $this->assertSame('pause', is_array($decision) ? $decision[0] : $decision);
        }
    }

    public function test_wordpress_text_dates_are_read_in_colombian_time(): void
    {
        $this->travelTo('2026-12-21 21:50:00');
        // Editado a las 16:41 de Colombia, que son las 21:41 UTC.
        $row = (object) ['estado' => 'Publico', 'fecha_actualizacion' => null, 'cct_modified' => '2026-12-21 16:41:45'];
        $this->assertSame('2026-12-21 21:41:45', PortalSyncPolicy::modifiedAt($row)->toDateTimeString());
        $sync = new PropertySyncStatus(['sync_status' => 'synced', 'external_id' => '1', 'last_synced_at' => '2026-12-21 21:35:00']);
        foreach ([new AutoSyncCiencuadras(), new AutoSyncFincaraiz(), new AutoSyncProppit()] as $command) {
            $decision = (new ReflectionMethod($command, 'decision'))->invoke($command, $row, $sync);
            $this->assertSame('update', is_array($decision) ? $decision[0] : $decision, 'un cambio posterior a la última sincronización no se pierde');
        }
        $this->assertSame('2026-12-21 21:45:00', PortalSyncPolicy::modifiedAt((object) ['cct_modified' => '2026-12-21 21:45:00'])->toDateTimeString());
    }

    public function test_a_property_that_changes_state_while_pending_is_not_left_waiting(): void
    {
        $decide = fn (string $state, string $target, int $minutes) => (new ReflectionMethod(AutoSyncCiencuadras::class, 'decision'))->invoke(new AutoSyncCiencuadras(),
            (object) ['estado' => $state], new PropertySyncStatus(['sync_status' => 'pending', 'last_response' => ['target_status' => $target], 'last_attempt_at' => now()->subMinutes($minutes)]));
        $this->assertNull($decide('Arrendado', 'A', 20));
        $this->assertSame(['pause', 'I'], $decide('Arrendado', 'A', 70));
        $this->assertSame(['publish', 'A'], $decide('Publico', 'I', 70));

        $proppit = (new ReflectionMethod(AutoSyncProppit::class, 'decision'));
        $pending = new PropertySyncStatus(['sync_status' => 'pending', 'external_id' => '1']);
        $this->assertSame('pause', $proppit->invoke(new AutoSyncProppit(), (object) ['estado' => 'Vendido'], $pending));
        $this->assertNull($proppit->invoke(new AutoSyncProppit(), (object) ['estado' => 'Publico'], $pending));
    }

    public function test_incomplete_data_is_checked_again_once_a_day(): void
    {
        $sync = fn (int $hours) => new PropertySyncStatus(['last_attempt_at' => now()->subHours($hours), 'attempts' => 5,
            'last_error' => 'Proppit requiere totalArea para lotes.', 'last_response' => ['validation_errors' => ['x']]]);
        $this->assertFalse(PortalSyncPolicy::retryError((object) [], $sync(20)));
        $this->assertTrue(PortalSyncPolicy::retryError((object) [], $sync(25)));
    }

    public function test_recoverable_portal_rejections_are_retried_once_a_day(): void
    {
        foreach (['Ad not processed yet', 'No se pudieron cargar las fotos del inmueble.', 'El inmueble que desea actualizar no existe',
            'Listing has no photos.', 'Error Sending Data to Fincaraiz Core', "Duplicate entry '1785811329' for key 'codigo'"] as $error) {
            $sync = fn (int $hours) => new PropertySyncStatus(['last_attempt_at' => now()->subHours($hours), 'attempts' => 100, 'last_error' => $error]);
            $this->assertFalse(PortalSyncPolicy::retryError((object) [], $sync(20)));
            $this->assertTrue(PortalSyncPolicy::retryError((object) [], $sync(25)));
        }
    }

    public function test_retries_are_delayed_and_unknown_identity_is_never_republished_after_an_edit(): void
    {
        $row = (object) ['cct_modified' => now()->subMinute()->toDateTimeString()];
        $sync = new PropertySyncStatus(['last_attempt_at' => now()->subDays(2), 'attempts' => 13000,
            'last_error' => 'remote_identity_unknown']);
        $this->assertFalse(PortalSyncPolicy::retryError($row, $sync));
        $sync->last_error = 'No quota';
        $this->assertTrue(PortalSyncPolicy::retryError((object) [], $sync));
        $sync->last_attempt_at = now();
        $this->assertFalse(PortalSyncPolicy::retryError((object) [], $sync));
        $sync->last_attempt_at = now()->subDays(2);
        $sync->last_error = 'Invalid address';
        $this->assertFalse(PortalSyncPolicy::retryError((object) [], $sync));
        $this->assertTrue(PortalSyncPolicy::retryError($row, $sync));
    }

    public function test_old_active_listing_does_not_confirm_pending_or_failed_updates(): void
    {
        $active = ['ok' => true, 'data' => ['message' => [['active' => 'Activo']]]];
        $this->assertSame('pending', CiencuadrasOperationState::resolve(['ok' => true], null, $active, 'A'));
        $this->assertSame('error', CiencuadrasOperationState::resolve(['ok' => true, 'data' => ['status' => 'error']], null, $active, 'A'));
        $this->assertSame('pending', CiencuadrasOperationState::resolve(null, ['ok' => true, 'data' => ['status' => 'success', 'message' => 'Pending to be processed']], $active, 'A'));
        $this->assertSame('synced', CiencuadrasOperationState::resolve(null, ['ok' => true, 'data' => [['message' => ['status' => 'success']]]], $active, 'A'));
        $this->assertSame('pending', CiencuadrasOperationState::resolve(null, null, $active, 'I'));
        $this->assertSame('paused', CiencuadrasOperationState::resolve(null, null, ['withdrawal_confirmed' => true], 'I'));
    }

    public function test_withdrawal_is_confirmed_only_when_no_copy_stays_in_the_inventory(): void
    {
        config(['portals.ciencuadras.property_code_prefix' => '22130-']);
        foreach (['22130-PPPP123' => false, '22130-P999' => true] as $listed => $confirmed) {
            $client = Mockery::mock(CiencuadrasClient::class);
            $client->shouldReceive('consultAllProperties')->once()->andReturn(['ok' => true, 'data' => ['message' => [['propertyCode' => $listed]]]]);
            // El portal da por inactivo el registro viejo aunque el anuncio nuevo siga publicado: no se le pregunta.
            $client->shouldNotReceive('consultProperty');
            $result = (new CiencuadrasActiveProperties($client))->consultForWithdrawal('22130-P123', new PortalCredential());
            $this->assertSame($confirmed, $result['result']['withdrawal_confirmed'], $listed);
        }
    }

    public function test_the_inventory_decides_what_is_published_and_returns_every_copy(): void
    {
        config(['portals.ciencuadras.property_code_prefix' => '22130-']);
        $client = Mockery::mock(CiencuadrasClient::class);
        $client->shouldReceive('consultAllProperties')->andReturn(['ok' => true, 'data' => ['message' => [
            ['propertyCode' => '22130-PPPPP123'], ['propertyCode' => '22130-P123'],
        ]]]);
        // Solo se consulta lo que no está en el inventario; un «Activo» fuera de él es un dato viejo.
        $client->shouldReceive('consultProperties')->once()->with(['22130-999', '22130-P999', '22130-PP999'], Mockery::any())
            ->andReturnUsing(fn ($codes) => collect($codes)->mapWithKeys(fn ($code) => [$code => ['ok' => true, 'data' => [
                'message' => $code === '22130-P999' ? [['propertyCode' => $code, 'active' => 'Activo', 'status' => '0']] : 'El inmueble no existe',
            ]]])->all());
        $states = (new CiencuadrasActiveProperties($client))->inspectSourceCodes(['123', '999'], new PortalCredential());
        $this->assertSame(['active', '22130-P123', ['22130-P123', '22130-PPPPP123']],
            [$states['123']['state'], $states['123']['portal_code'], $states['123']['references']]);
        $this->assertSame(['inactive', false], [$states['999']['state'], $states['999']['listed']]);
        $this->assertTrue(CiencuadrasActiveProperties::withdrawalResult($states['999'])['withdrawal_confirmed']);
        $this->assertFalse(CiencuadrasActiveProperties::withdrawalResult($states['123'])['withdrawal_confirmed']);
        $this->assertFalse(CiencuadrasActiveProperties::withdrawalResult(null)['withdrawal_confirmed']);
    }

    public function test_an_unconfirmed_ciencuadras_withdrawal_is_retried_but_a_recent_one_is_not(): void
    {
        $command = new AutoSyncCiencuadras();
        $decision = fn (string $state, int $hours, string $target) => (new ReflectionMethod($command, 'decision'))->invoke($command, (object) ['estado' => $state],
            new PropertySyncStatus(['sync_status' => 'pending', 'last_attempt_at' => now()->subHours($hours), 'last_response' => ['target_status' => $target]]));
        $this->assertSame(['pause', 'I'], $decision('Arrendado', 30, 'I'));
        $this->assertNull($decision('Arrendado', 1, 'I'));
        $this->assertSame(['publish', 'A'], $decision('Publico', 30, 'I'), 'volvió a estar público');
        $this->assertNull($decision('Publico', 5, 'A'));
        $this->assertSame(['publish', 'A'], $decision('Publico', 30, 'A'), 'Ciencuadras ya olvidó esa solicitud');
    }

    public function test_empty_ciencuadras_answers_are_asked_again(): void
    {
        config(['portals.ciencuadras.api_url' => 'https://portal.test']);
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, [], ''),
            new Response(200, [], '{"message":[{"active":"Activo"}]}'),
        ])), 'http_errors' => false]);
        $result = (new CiencuadrasClient($http))->consultProperties(['123'], new PortalCredential());
        $this->assertSame('Activo', $result['123']['data']['message'][0]['active']);
    }

    public function test_a_rejected_ciencuadras_withdrawal_waits_an_hour_before_trying_again(): void
    {
        $decision = fn (int $minutes) => (new ReflectionMethod(AutoSyncCiencuadras::class, 'decision'))->invoke(new AutoSyncCiencuadras(),
            (object) ['estado' => 'Arrendado'], new PropertySyncStatus(['sync_status' => 'error', 'last_attempt_at' => now()->subMinutes($minutes)]));
        $this->assertNull($decision(10));
        $this->assertSame(['pause', 'I'], $decision(70));
    }

    public function test_withdrawal_does_not_treat_a_malformed_response_as_missing(): void
    {
        config(['portals.ciencuadras.property_code_prefix' => '22130-']);
        $client = Mockery::mock(CiencuadrasClient::class);
        $client->shouldReceive('consultAllProperties')->andReturn(['ok' => true, 'data' => ['message' => []]]);
        $result = (new CiencuadrasActiveProperties($client))->consultForWithdrawal('123', new PortalCredential());
        $this->assertFalse($result['result']['withdrawal_confirmed']);
    }

    public function test_failed_variant_lookup_cannot_be_treated_as_a_missing_property(): void
    {
        config(['portals.ciencuadras.property_code_prefix' => '22130-']);
        $client = Mockery::mock(CiencuadrasClient::class);
        $client->shouldReceive('consultAllProperties')->andReturn(['ok' => true, 'data' => ['message' => []]]);
        $client->shouldReceive('consultProperties')->andReturn([
            '22130-123' => ['ok' => true, 'data' => ['message' => 'El inmueble no existe']],
            '22130-P123' => ['ok' => false, 'data' => ['error' => 'timeout']],
            '22130-PP123' => ['ok' => true, 'data' => ['message' => 'El inmueble no existe']],
        ]);
        $state = (new CiencuadrasActiveProperties($client))->inspectSourceCodes(['123'], new PortalCredential())->get('123');
        $this->assertSame('unavailable', $state['state']);
    }

    public function test_http_500_is_a_failure_even_when_guzzle_does_not_throw(): void
    {
        config(['portals.ciencuadras.api_url' => 'https://portal.test']);
        $http = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(500, [], '{"message":"failure"}'),
            new Response(503, [], '{}'),
            new Response(502, [], '{}'),
            new Response(502, [], '{}'),
        ])), 'http_errors' => false]);
        $client = new CiencuadrasClient($http);
        $this->assertFalse($client->updateProperty(['propertyCode' => '123'], new PortalCredential())['ok']);
        $this->assertFalse($client->login(['username' => 'test', 'password' => 'test'])['ok']);
        $this->assertFalse($client->consultProperties(['123'], new PortalCredential())['123']['ok']);
    }

    public function test_catalog_counts_raw_duplicates_and_normalizes_repeated_p_prefixes(): void
    {
        config(['portals.ciencuadras.property_code_prefix' => '22130-']);
        $inventory = Mockery::mock(CiencuadrasActiveProperties::class)->makePartial();
        $inventory->shouldReceive('inventory')->once()->with(true)->andReturn(collect([
            ['propertyCode' => '22130-123'], ['propertyCode' => '22130-P123'],
            ['propertyCode' => '22130-PP123'], ['propertyCode' => '22130-PP123'],
            ['propertyCode' => '22130-P456'],
        ]));
        $service = new class(Mockery::mock(WordPressPropertyRepository::class), $inventory,
            Mockery::mock(FincaraizClient::class), Mockery::mock(MercadoLibreClient::class), Mockery::mock(ProppitClient::class)) extends PortalCatalogAuditService {
            protected function registryCodes(Integration $integration, ?string $environment): Collection { return collect(); }
        };
        $result = (new ReflectionMethod($service, 'auditCiencuadras'))->invoke($service,
            new Integration(['slug' => 'ciencuadras']), collect(['123', '789']));
        $this->assertSame(5, $result['remote_rows']);
        $this->assertSame(2, $result['remote_active']);
        $this->assertSame(3, $result['duplicate_rows']);
        $this->assertSame(['456'], $result['details']['extra']);
        $this->assertSame(['789'], $result['details']['missing']);
    }
}
