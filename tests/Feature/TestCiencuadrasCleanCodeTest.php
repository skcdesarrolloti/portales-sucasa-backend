<?php

namespace Tests\Feature;

use App\Services\Portals\CiencuadrasClient;
use App\Services\Portals\CiencuadrasPropertyMapper;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TestCiencuadrasCleanCodeTest extends TestCase
{
    private function prepare(string $state, array $variants, array $errors, int $sends): void
    {
        config(['portals.ciencuadras.property_code_prefix' => '22130-', 'database.connections.wordpress' => config('database.connections.sqlite')]);
        DB::purge('wordpress');
        DB::connection('wordpress')->setPdo(DB::connection()->getPdo());
        Schema::create('wp_jet_cct_inmuebles', function (Blueprint $t) {
            $t->string('codigo'); $t->string('estado'); $t->string('cct_status')->default('publish');
        });
        DB::table('wp_jet_cct_inmuebles')->insert(['codigo' => '123', 'estado' => $state]);

        $client = Mockery::mock(CiencuadrasClient::class)->makePartial();
        $client->shouldReceive('login')->andReturn(['ok' => true, 'data' => ['token' => 't']]);
        $client->shouldReceive('consultAllProperties')->andReturn(['ok' => true, 'data' => ['message' => array_map(fn ($c) => ['propertyCode' => $c], array_keys($variants))]]);
        $client->shouldReceive('consultProperties')->andReturnUsing(fn ($codes) => collect($codes)->mapWithKeys(fn ($c) => [$c => ['ok' => true, 'data' => [
            'message' => match ($variants[$c] ?? null) { null => 'no existe', 'SIN' => null, default => [['id' => 1, 'active' => $variants[$c]]] }]]])->all());
        $client->shouldReceive('updateProperty')->times($sends)->withArgs(fn ($payload) => $payload['propertyCode'] === '123')
            ->andReturn(['ok' => true, 'data' => ['idRequest' => 'abc']]);
        $this->app->instance(CiencuadrasClient::class, $client);
        $mapper = Mockery::mock(CiencuadrasPropertyMapper::class);
        $mapper->shouldReceive('fromCode')->andReturn(['payload' => ['propertyCode' => '123'], 'errors' => $errors]);
        $this->app->instance(CiencuadrasPropertyMapper::class, $mapper);
    }

    public function test_it_only_sends_once_and_only_when_asked(): void
    {
        $this->prepare('Publico', ['22130-P123' => 'Eliminado', '22130-PP123' => 'Activo'], [], 1);
        $this->artisan('ciencuadras:test-clean-code', ['code' => '123'])->assertSuccessful();
        $this->artisan('ciencuadras:test-clean-code', ['code' => '123', '--send' => true])->expectsOutputToContain('--request=abc')->assertSuccessful();
    }

    #[DataProvider('unsafe')]
    public function test_it_does_not_send_when_something_does_not_match(string $state, array $variants, array $errors): void
    {
        $this->prepare($state, $variants, $errors, 0);
        $this->artisan('ciencuadras:test-clean-code', ['code' => '123', '--send' => true])->assertFailed();
    }

    public static function unsafe(): array
    {
        return [
            'no público' => ['Arrendado', ['22130-P123' => 'Activo'], []],
            'dos visibles' => ['Publico', ['22130-P123' => 'Activo', '22130-PP123' => 'Activo'], []],
            'ninguna visible' => ['Publico', ['22130-P123' => 'Eliminado'], []],
            'sin respuesta' => ['Publico', ['22130-P123' => 'Activo', '22130-PP123' => 'SIN'], []],
            'falta el contacto' => ['Publico', ['22130-P123' => 'Activo'], ['Falta el contacto.']],
        ];
    }
}
