<?php

namespace Tests\Feature;

use App\Services\Portals\PortalOrigins;
use App\Services\Portals\PortalResults;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalOriginsTest extends TestCase
{
    private static function event(string $channel, string $day, ?string $time = null, string $source = 'call'): array
    {
        return ['channel' => $channel, 'day' => $day, 'time' => $time, 'source' => $source, 'phone' => 'x'];
    }

    public function test_the_first_channel_wins_and_the_rest_assist(): void
    {
        // Caso 87663 de la auditoría: Proppit el 3 de julio, Finca Raíz el 17 y la tarea quedó como Finca Raíz.
        $result = PortalOrigins::resolve([self::event('fincaraiz', '2026-07-17'), self::event('proppit', '2026-07-03'), self::event('proppit', '2026-07-03')], [], '2026-07-17', 'fincaraiz');
        $this->assertSame(['proppit', '2026-07-03', ['fincaraiz'], 'confirmed'], [$result['first_channel'], $result['first_on'], $result['assisting'], $result['status']]);
        // Lo de hace más de 60 días o de su búsqueda anterior no cuenta.
        $this->assertSame('fincaraiz', PortalOrigins::resolve([self::event('proppit', '2026-05-01'), self::event('fincaraiz', '2026-07-17')], [], '2026-07-17', 'fincaraiz')['first_channel']);
        $this->assertSame('fincaraiz', PortalOrigins::resolve([self::event('proppit', '2026-07-03'), self::event('fincaraiz', '2026-07-17')], [], '2026-07-17', 'fincaraiz', '2026-07-05')['first_channel']);
        $none = PortalOrigins::resolve([], [], '2026-07-17', 'Aviso');
        $this->assertSame(['pending', 'no_events', 'Aviso'], [$none['status'], $none['reason'], $none['first_channel']]);
    }

    public function test_a_tie_or_a_doubtful_identity_is_not_decided(): void
    {
        $tie = PortalOrigins::resolve([self::event('proppit', '2026-07-03'), self::event('fincaraiz', '2026-07-03', '09:00:00')], [], '2026-07-03', 'proppit');
        $this->assertSame(['ambiguous', 'same_day'], [$tie['status'], $tie['reason']]);
        $timed = PortalOrigins::resolve([self::event('proppit', '2026-07-03', '10:00:00'), self::event('fincaraiz', '2026-07-03', '09:00:00')], [], '2026-07-03', 'proppit');
        $this->assertSame(['confirmed', 'fincaraiz', true], [$timed['status'], $timed['first_channel'], $timed['first_has_time']]);
        $identity = PortalOrigins::resolve([self::event('fincaraiz', '2026-07-17')], [self::event('proppit', '2026-07-03')], '2026-07-17', 'fincaraiz');
        $this->assertSame(['ambiguous', 'identity', 'fincaraiz', []], [$identity['status'], $identity['reason'], $identity['first_channel'], $identity['assisting']]);
        // Si el dudoso vino después, no cambia quién fue primero.
        $this->assertSame('confirmed', PortalOrigins::resolve([self::event('fincaraiz', '2026-07-03')], [self::event('proppit', '2026-07-10')], '2026-07-17', 'fincaraiz')['status']);
    }

    public function test_calls_and_portal_files_are_joined_without_personal_data_and_late_data_keeps_the_previous_result(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00', 'America/Bogota'));
        config(['database.connections.wordpress' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('wordpress');
        $wp = Schema::connection('wordpress');
        $wp->create('wp_jet_cct_tickets', function (Blueprint $table): void {
            $table->integer('_ID'); $table->integer('fecha');
            foreach (['tema_ayuda', 'medio', 'id_llamada', 'celular_solicitante', 'celular_wsp', 'correo_solicitante'] as $column) {
                $table->string($column)->nullable();
            }
        });
        $wp->create('wp_jet_cct_cct_llamadas', function (Blueprint $table): void {
            $table->increments('_ID'); $table->integer('fecha');
            foreach (['tema_ayuda', 'medio', 'celular', 'celular_wsp', 'email'] as $column) {
                $table->string($column)->nullable();
            }
        });
        foreach (['integrations' => ['name', 'slug'], 'properties' => ['code', 'title', 'deleted_at'], 'property_sync_statuses' => ['property_id', 'integration_id', 'external_id', 'external_url']] as $name => $columns) {
            Schema::create($name, function (Blueprint $table) use ($columns): void {
                $table->id(); $table->timestamps();
                foreach ($columns as $column) {
                    $table->string($column)->nullable();
                }
            });
        }
        (require database_path('migrations/2026_12_21_000003_create_portal_results_tables.php'))->up();
        (require database_path('migrations/2026_12_22_000003_create_portal_origins_table.php'))->up();
        $at = fn (string $date): int => Carbon::parse($date, 'America/Bogota')->timestamp;
        DB::connection('wordpress')->table('wp_jet_cct_tickets')->insert([
            ['_ID' => 1, 'fecha' => $at('2026-12-10 08:00'), 'tema_ayuda' => 'Arriendo', 'medio' => 'Finca Raíz', 'celular_solicitante' => '300 111 2233', 'correo_solicitante' => 'ana@example.com'],
            ['_ID' => 2, 'fecha' => $at('2026-12-11 08:00'), 'tema_ayuda' => 'Arriendo', 'medio' => 'Aviso', 'celular_solicitante' => '3005550000', 'correo_solicitante' => 'notiene@example.com'],
        ]);
        // El teléfono se corrigió en la tarea: la une la llamada que la creó.
        DB::connection('wordpress')->table('wp_jet_cct_tickets')->insert(['_ID' => 3, 'fecha' => $at('2026-12-12 08:00'), 'tema_ayuda' => 'Arriendo', 'medio' => 'Proppit', 'id_llamada' => '2', 'celular_solicitante' => '3009998877', 'correo_solicitante' => '']);
        $call = fn (string $date, string $medium, string $phone, string $email): array => ['fecha' => $at($date), 'tema_ayuda' => 'Arriendo', 'medio' => $medium, 'celular' => $phone, 'email' => $email];
        DB::connection('wordpress')->table('wp_jet_cct_cct_llamadas')->insert([
            $call('2026-12-10', 'Finca Raíz', '+57 3001112233', 'ana@example.com'), $call('2026-12-11', 'Aviso', '3005550000', 'notiene@example.com'),
            // Un correo que usan muchos no identifica a nadie.
            $call('2026-12-01', 'Proppit', '3110000001', 'notiene@example.com'), $call('2026-12-01', 'Proppit', '3110000002', 'notiene@example.com'),
        ]);

        $this->artisan('portals:origins', ['--dry-run' => true])->expectsOutputToContain('Confirmadas: 3 (otro canal llegó primero en 1)')->assertSuccessful();
        $this->assertSame(0, DB::table('portal_origins')->count());
        $this->artisan('portals:origins')->assertSuccessful();
        $this->assertSame(['fincaraiz', 'Aviso', 'Aviso'], DB::table('portal_origins')->orderBy('ticket_id')->pluck('first_channel')->all());

        // Se carga el archivo de Ciencuadras: Ana había escrito allá antes.
        app(PortalResults::class)->import('ciencuadras', [['date' => '2026-12-05 09:30:00', 'reference' => '1', 'phone' => '3001112233']]);
        $this->artisan('portals:origins')->expectsOutputToContain('otro canal llegó primero en 2')->assertSuccessful();
        $row = DB::table('portal_origins')->where('ticket_id', 1)->first();
        $this->assertSame(['ciencuadras', '["fincaraiz"]', 1, 1, 'fincaraiz'], [$row->first_channel, $row->assisting, (int) $row->calls, (int) $row->leads, $row->ticket_channel]);
        $this->assertSame('fincaraiz', json_decode($row->previous, true)['first_channel']);
        $this->artisan('portals:origins')->expectsOutputToContain('Cambiaron: 0')->assertSuccessful();
        $stored = json_encode(DB::table('portal_origins')->get());
        foreach (['3001112233', 'ana@example.com'] as $personal) {
            $this->assertStringNotContainsString($personal, $stored);
        }
        Carbon::setTestNow();
    }
}
