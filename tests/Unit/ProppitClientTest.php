<?php

namespace Tests\Unit;

use App\Services\Portals\ProppitClient;
use App\Services\Portals\ProppitPropertyMapper;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProppitClientTest extends TestCase
{
    private const ID = '7ff0e6f9-1e52-4a69-b07b-45882e21b1bc';

    private const OTHER = '0b1c2d3e-4f5a-4b6c-8d7e-9f0a1b2c3d4e';

    private array $requests = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('portals.proppit.api_url', 'https://real-time.proppit.test/api/v2');
        config()->set('portals.proppit.country', 'CO');
    }

    public function test_reference_id_preserves_the_original_property_code_without_prefixes(): void
    {
        $mapper = new ProppitPropertyMapper;

        $this->assertSame('53824', $mapper->referenceId(' 53824 '));
        $this->assertSame('SC-53824', $mapper->referenceId('SC-53824'));
    }

    public function test_payload_uses_global_contact_approximate_location_and_proppit_feature_flags(): void
    {
        config()->set('portals.proppit.publisher_external_id', 'sucasa');
        config()->set('portals.proppit.default_contact_name', 'Contacto Global');
        config()->set('portals.proppit.default_contact_email', 'global@example.test');
        config()->set('portals.proppit.default_contact_phone', '+573001112233');
        config()->set('portals.proppit.location_visibility', 'approximate');
        config()->set('portals.proppit.boosted_weekly_limit', 0);

        $payload = (new TestableProppitPropertyMapper)->payloadForTest((object) [
            'codigo' => '53824',
            'descripcion' => 'Casa amplia con piscina, gimnasio, parqueadero y colegios cerca.',
            'datos_adicionales' => '',
            'punto_referencia' => '',
            'area_construida' => 120,
            'area_terreno' => 160,
            'foto_portada' => '',
            'galeria' => '',
            'video' => 'https://www.youtube.com/watch?v=abc123xyz',
            'tipo_negocio' => 'Venta',
            'precio_venta' => 450000000,
            'precio_arriendo' => '',
            'tipo_inmueble' => 'Casa',
            'estrato' => 4,
            'ciudad' => 'Cartagena',
            'barrio' => 'Manga',
            'latitud' => '10.4',
            'longitud' => '-75.5',
            'direccion_fisica' => 'Direccion exacta',
            'direccion' => '',
            'precio_admin' => '',
            'copropiedad' => '',
            'area_privada' => 100,
            'habitaciones' => 3,
            'banos' => 2,
            'parqueaderos' => 1,
            'amoblado' => '',
            'proppit_promocionado' => 'si',
            'promocion_premium' => '',
            'interiores' => 'Cocina integral, aire acondicionado',
            'exteriores' => 'Piscina, terraza, balcon',
            'alrededores' => 'Cerca de centros comerciales, colegios y parques',
            'zonas_sociales' => 'Gimnasio',
            'servicios_publicos' => 'Agua, gas natural',
            'luz' => 'si',
            'agua' => 'si',
            'gas' => 'si',
            'vigilancia' => 'si',
            'parqueadero' => 'si',
        ]);

        $this->assertSame([
            'name' => 'Contacto Global',
            'email' => 'global@example.test',
            'phone' => '+573001112233',
            'whatsapp' => '+573001112233',
        ], $payload['contact']);
        $this->assertSame('approximate', $payload['property']['location']['visibility']);
        $this->assertTrue($payload['isBoosted']);
        $this->assertSame([
            ['url' => 'https://www.youtube.com/watch?v=abc123xyz'],
        ], $payload['multimedia']['videos']);
        $this->assertContains('swimming pool', $payload['amenities']);
        $this->assertContains('gym', $payload['amenities']);
        $this->assertContains('shopping mall', $payload['property']['location']['nearbyLocations']);
        $this->assertContains('school', $payload['property']['location']['nearbyLocations']);
    }

    public function test_publish_payload_is_boosted_immediately_when_promo_slots_are_enabled(): void
    {
        config()->set('portals.proppit.boost_new_listings', true);
        config()->set('portals.proppit.boosted_weekly_limit', 1);

        $payload = (new ProppitPropertyMapper)->boostOnPublish([
            'referenceId' => '103025',
            'isBoosted' => false,
        ]);

        $this->assertTrue($payload['isBoosted']);

        // Con el plan lleno no se destaca: Proppit dejaría el anuncio sin publicar.
        config()->set('portals.proppit.boosted_plan_limit', 1);
        Schema::create('portal_catalog_listings', function (Blueprint $t) {
            $t->id(); $t->string('portal'); $t->boolean('active'); $t->boolean('boosted')->nullable();
        });
        DB::table('portal_catalog_listings')->insert(['portal' => 'proppit', 'active' => 1, 'boosted' => 1]);
        $this->assertFalse((new ProppitPropertyMapper)->boostOnPublish(['isBoosted' => true])['isBoosted']);
    }

    public function test_sale_and_rent_properties_are_sent_to_proppit_as_rent_only(): void
    {
        config()->set('portals.proppit.publisher_external_id', 'sucasa');
        config()->set('portals.proppit.default_contact_name', 'Contacto Global');
        config()->set('portals.proppit.default_contact_email', 'global@example.test');
        config()->set('portals.proppit.default_contact_phone', '+573001112233');
        config()->set('portals.proppit.location_visibility', 'approximate');
        config()->set('portals.proppit.boosted_weekly_limit', 0);

        $payload = (new TestableProppitPropertyMapper)->payloadForTest($this->row());

        $this->assertSame([
            ['type' => 'rent', 'price' => ['value' => 2500000.0, 'currency' => 'COP']],
        ], $payload['operations']);
    }

    public function test_get_publisher_returns_its_activation_state(): void
    {
        $client = $this->clientWith([
            new Response(200, [], json_encode([
                'id' => 'sucasa',
                'publishingEnabled' => true,
            ])),
        ]);

        $result = $client->getPublisher('sucasa', 'token');

        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['data']['publishingEnabled']);
    }

    public function test_get_publisher_preserves_proppit_request_id_on_404(): void
    {
        $client = $this->clientWith([
            new Response(404, [], json_encode([
                'status' => 404,
                'requestId' => 'request-123',
                'error' => 'Publisher not found',
            ])),
        ]);

        $result = $client->getPublisher('missing', 'token');

        $this->assertFalse($result['ok']);
        $this->assertSame(404, $result['data']['status']);
        $this->assertSame('Publisher not found', $result['data']['body']['error']);
        $this->assertSame('request-123', $result['data']['body']['requestId']);
    }

    public function test_create_publisher_posts_the_expected_payload(): void
    {
        $client = $this->clientWith([
            new Response(201, [], json_encode([
                'id' => 'sucasa',
                'name' => 'Su Casa Inmobiliaria',
                'publishingEnabled' => false,
            ])),
        ]);

        $result = $client->createPublisher([
            'id' => 'sucasa',
            'name' => 'Su Casa Inmobiliaria',
        ], 'token');

        $this->assertTrue($result['ok']);
        $this->assertSame(201, $result['status']);
        $this->assertSame('sucasa', $result['data']['id']);
        $this->assertFalse($result['data']['publishingEnabled']);
    }

    public function test_listing_lookup_tells_apart_visible_hidden_processing_and_missing(): void
    {
        $client = $this->clientWith([
            new Response(200, [], '{"id":"'.self::ID.'","status":"published"}'),
            new Response(200, [], '{"id":"'.self::ID.'","status":"unpublished"}'),
            new Response(404, [], '{"error":"Listing not processed yet"}'),
            new Response(404, [], '{"error":"Listing not found"}'), new Response(404, [], '{"error":"Ad not found"}'),
            new Response(500, [], '{"error":"Internal"}'),
        ]);
        $states = array_map(fn () => ProppitClient::visibility($client->findListing('100', 'token', self::ID)), range(1, 5));

        $this->assertSame(['published', 'hidden', 'processing', 'missing', 'unknown'], $states);
        $this->assertSame('https://real-time.proppit.test/api/proppit/listings/'.self::ID, (string) $this->requests[0]['request']->getUri());
        $this->assertStringContainsString('/api/v2/proppit/CO/ads/100', (string) $this->requests[4]['request']->getUri());
    }

    public function test_saving_updates_the_existing_listing_instead_of_duplicating_it(): void
    {
        $client = $this->clientWith([
            new Response(409, [], '{"error":"Listing already exists with id \''.self::ID.'\'"}'),
            new Response(200, [], '{"id":"'.self::ID.'","referenceId":"100"}'),
            new Response(404, [], '{"error":"Listing not found"}'),
            new Response(201, [], '{"id":"'.self::OTHER.'","referenceId":"100"}'),
        ]);

        $existing = $client->saveListing(['referenceId' => '100'], 'token');
        $recreated = $client->saveListing(['referenceId' => '100'], 'token', self::ID);

        $this->assertSame([true, self::ID, false], [$existing['ok'], $existing['listing_id'], $existing['created']]);
        $this->assertSame([true, self::OTHER, true], [$recreated['ok'], $recreated['listing_id'], $recreated['created']]);
        $this->assertSame(['POST', 'PUT', 'PUT', 'POST'], array_map(fn ($item) => $item['request']->getMethod(), $this->requests));
        foreach ($this->requests as $item) {
            $this->assertStringNotContainsString('/ads', (string) $item['request']->getUri());
        }
    }

    public function test_withdrawal_accepts_only_an_explicit_missing_ad_as_already_absent(): void
    {
        $client = $this->clientWith([
            new Response(204),
            new Response(404, [], '{"error":"Listing not found"}'), new Response(404, [], '{"error":"Ad not found","requestId":"absent-123"}'),
            // El id guardado ya no vale, pero el anuncio sigue vivo con otro: se retira ese.
            new Response(404, [], '{"error":"Listing not found"}'), new Response(200, [], '{"id":"'.self::OTHER.'","status":"published"}'), new Response(204),
            new Response(404, [], '{"error":"Publisher not found"}'), new Response(401, [], '{"error":"Unauthorized"}'),
        ]);

        $this->assertTrue($client->deleteListing('100', 'token', self::ID)['ok']);
        $absent = $client->deleteListing('100', 'token', self::ID);
        $this->assertSame([true, true, 'absent-123'], [$absent['ok'], $absent['already_absent'], $absent['data']['body']['requestId']]);
        $this->assertTrue($client->deleteListing('100', 'token', self::ID)['ok']);
        $this->assertStringEndsWith('/'.self::OTHER, (string) $this->requests[5]['request']->getUri());
        $this->assertFalse($client->deleteListing('200', 'token')['ok']);
        $this->assertFalse($client->deleteListing('200', 'token', self::ID)['ok']);
    }

    public function test_get_ads_uses_the_id_when_known_and_the_reference_otherwise(): void
    {
        config()->set('portals.proppit.publisher_external_id', 'sucasa');
        $client = $this->clientWith([
            new Response(200, [], '{"id":"'.self::ID.'","status":"published"}'),
            new Response(404, [], '{"error":"Ad not found"}'),
        ]);

        $results = $client->getAds(['100', '200'], 'token', 1, ['100' => self::ID]);

        $this->assertTrue($results['100']['ok']);
        $this->assertSame([false, 404], [$results['200']['ok'], $results['200']['status']]);
        $this->assertStringEndsWith('/api/proppit/listings/'.self::ID, (string) $this->requests[0]['request']->getUri());
        $this->assertStringContainsString('/ads/200?externalId=sucasa', (string) $this->requests[1]['request']->getUri());
    }

    public function test_lots_use_the_land_area_when_the_built_area_is_zero(): void
    {
        config()->set('portals.proppit.publisher_external_id', 'sucasa');
        foreach (['0', '000', ''] as $built) {
            $payload = (new TestableProppitPropertyMapper)->payloadForTest($this->row(['tipo_inmueble' => 'Lote', 'area_construida' => $built, 'area_terreno' => '492.14']));
            $this->assertSame(492.14, $payload['totalArea']['value'] ?? null, "construida «{$built}»");
            $this->assertArrayNotHasKey('floorArea', $payload);
        }
    }

    private function row(array $changes = []): object
    {
        return (object) array_replace([
            'codigo' => '53825',
            'descripcion' => 'Apartamento amplio publicado como arriendo venta para Proppit.',
            'datos_adicionales' => '',
            'punto_referencia' => '',
            'area_construida' => 90,
            'area_terreno' => '',
            'foto_portada' => '',
            'galeria' => '',
            'video' => '',
            'tipo_negocio' => 'Arriendo/Venta',
            'precio_venta' => 320000000,
            'precio_arriendo' => 2500000,
            'tipo_inmueble' => 'Apartamento',
            'estrato' => 4,
            'ciudad' => 'Cartagena',
            'barrio' => 'Manga',
            'latitud' => '10.4',
            'longitud' => '-75.5',
            'direccion_fisica' => 'Direccion exacta',
            'direccion' => '',
            'precio_admin' => '',
            'copropiedad' => '',
            'area_privada' => 80,
            'habitaciones' => 2,
            'banos' => 2,
            'parqueaderos' => 1,
            'amoblado' => '',
            'proppit_promocionado' => '',
            'promocion_premium' => '',
            'interiores' => '',
            'exteriores' => '',
            'alrededores' => '',
            'zonas_sociales' => '',
            'servicios_publicos' => '',
            'luz' => 'si',
            'agua' => 'si',
            'gas' => 'si',
            'vigilancia' => '',
            'parqueadero' => 'si',
        ], $changes);
    }

    private function clientWith(array $responses): ProppitClient
    {
        $handler = new MockHandler($responses);
        $stack = HandlerStack::create($handler);
        $this->requests = [];
        $stack->push(Middleware::history($this->requests));

        return new ProppitClient(new Client([
            'handler' => $stack,
            'http_errors' => true,
        ]));
    }
}

class TestableProppitPropertyMapper extends ProppitPropertyMapper
{
    public function payloadForTest(object $row): array
    {
        return $this->payload($row);
    }

    protected function media(\stdClass $row): array
    {
        return ['https://example.test/photo.jpg'];
    }

    protected function postalCode(\stdClass $row): ?string
    {
        return '130001';
    }
}
