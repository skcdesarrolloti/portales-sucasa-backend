<?php

namespace App\Console\Commands;

use App\Models\PortalCredential;
use App\Services\Portals\CiencuadrasClient;
use App\Services\Portals\CiencuadrasPropertyMapper;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Prueba controlada: actualiza UN anuncio enviando su código sin la P, para saber si Ciencuadras deja de agregar letras.
 * Sin --send solo muestra el estado. No guarda nada en la base.
 */
class TestCiencuadrasCleanCode extends Command
{
    protected $signature = 'ciencuadras:test-clean-code
        {code : Código SKC del inmueble}
        {--send : Envía una actualización con los datos actuales de la ficha}
        {--request= : idRequest devuelto por el envío, para ver su resultado}';

    protected $description = 'Muestra las variantes de un anuncio en Ciencuadras y, con --send, prueba a actualizarlo con el código sin P.';

    public function handle(CiencuadrasClient $client, CiencuadrasPropertyMapper $mapper): int
    {
        $code = trim((string) $this->argument('code'));
        if (! ctype_digit($code)) {
            $this->error('Escribe el código SKC, solo números.');

            return self::FAILURE;
        }
        $login = $client->login();
        $token = ($login['ok'] ?? false) ? $client->extractToken($login['data'] ?? []) : null;
        if (! $token) {
            $this->error('No fue posible iniciar sesión en Ciencuadras.');

            return self::FAILURE;
        }
        $credential = new PortalCredential(['access_token' => $token]);

        $variants = $this->variants($client, $credential, $code);
        if ($variants === null) {
            $this->error('Ciencuadras no respondió el estado de todas las variantes. No se envió nada.');

            return self::FAILURE;
        }
        $this->table(['Código en Ciencuadras', 'ID', 'Estado', 'Venta', 'Canon'], $variants);

        if ($request = $this->option('request')) {
            $status = $client->consultStatus(['idRequest' => $request], $credential);
            $this->line('Solicitud: '.mb_substr((string) json_encode($status['data'] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 600));
        }
        if (! $this->option('send')) {
            $this->info('Solo consulta: no se envió nada.');

            return self::SUCCESS;
        }

        $rows = DB::connection('wordpress')->table('wp_jet_cct_inmuebles')->where('codigo', $code)->get(['estado', 'cct_status']);
        if ($rows->count() !== 1 || $rows[0]->estado !== 'Publico' || $rows[0]->cct_status !== 'publish') {
            $this->error('La ficha no está pública o está repetida. No se envió nada.');

            return self::FAILURE;
        }
        if (count(array_filter($variants, fn (array $row) => $row[2] === 'Activo')) !== 1) {
            $this->error('El anuncio no tiene exactamente una variante visible. No se envió nada.');

            return self::FAILURE;
        }
        $mapped = $mapper->fromCode($code, 'A');
        if ($mapped['errors'] !== [] || (string) $mapped['payload']['propertyCode'] !== $code) {
            $this->error('La ficha tiene datos pendientes: '.implode(' ', $mapped['errors']).' No se envió nada.');

            return self::FAILURE;
        }

        $result = $client->updateProperty($mapped['payload'], $credential);
        $idRequest = ($result['ok'] ?? false) ? $client->extractIdRequest($result['data'] ?? []) : null;
        if (! $idRequest) {
            $this->error('Ciencuadras no aceptó el envío: '.mb_substr((string) json_encode($result['data'] ?? null, JSON_UNESCAPED_UNICODE), 0, 400));

            return self::FAILURE;
        }
        $this->info("Enviado una vez con el código {$code}, sin P. No lo repitas.");
        $this->line("En unos 30 minutos ejecuta: php artisan ciencuadras:test-clean-code {$code} --request={$idRequest}");

        return self::SUCCESS;
    }

    /** Variantes que existen: [código, id, estado, venta, canon]; null si alguna no respondió. */
    private function variants(CiencuadrasClient $client, PortalCredential $credential, string $code): ?array
    {
        $prefix = (string) config('portals.ciencuadras.property_code_prefix', '22130-');
        $inventory = data_get($client->consultAllProperties($credential), 'data.message');
        if (! is_array($inventory)) {
            return null;
        }
        $codes = collect($inventory)->pluck('propertyCode')
            ->filter(fn ($item) => preg_match('/^'.preg_quote($prefix, '/').'P*'.$code.'$/i', (string) $item) === 1)
            ->merge(array_map(fn (int $n) => $prefix.str_repeat('P', $n).$code, range(0, 4)))->unique()->values()->all();
        $rows = [];
        foreach ($client->consultProperties($codes, $credential) as $variant => $result) {
            $message = $result['data']['message'] ?? null;
            if (! ($result['ok'] ?? false) || ! $message) {
                return null;
            }
            foreach (is_array($message) ? (array_is_list($message) ? $message : [$message]) : [] as $row) {
                $rows[] = [(string) $variant, $row['id'] ?? '', $row['active'] ?? '', $row['sellingPrice'] ?? '', $row['leasingFee'] ?? ''];
            }
        }

        return $rows;
    }
}
