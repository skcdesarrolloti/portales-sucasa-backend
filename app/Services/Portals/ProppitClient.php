<?php

namespace App\Services\Portals;

use App\Models\PropertySyncStatus;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Pool;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class ProppitClient
{
    public function __construct(protected Client $http) {}

    public function token(?array $credentials = null): array
    {
        $credentials ??= [
            'user' => config('portals.proppit.user'),
            'password' => config('portals.proppit.password'),
        ];

        return $this->request('POST', '/token', [
            'json' => $credentials,
            'auth' => false,
        ]);
    }

    /** Id que Proppit dio al anuncio, según la última respuesta guardada. */
    public static function listingId(?array $response): ?string
    {
        foreach (['listing_id', 'response.listing_id', 'response.data.id', 'data.id'] as $path) {
            $id = data_get($response, $path);
            if (is_string($id) && Str::isUuid($id)) {
                return $id;
            }
        }

        return null;
    }

    /** Referencia => id de todos los anuncios registrados en el panel. */
    public function knownIds(int $integrationId): array
    {
        return PropertySyncStatus::query()->where('integration_id', $integrationId)->whereNotNull('external_id')
            ->get(['id', 'external_id', 'last_response'])
            ->mapWithKeys(fn (PropertySyncStatus $sync) => [trim((string) $sync->external_id) => self::listingId($sync->last_response)])
            ->filter()->all();
    }

    /**
     * Crea el anuncio, o lo actualiza si ya existe. Nunca deja dos con la misma referencia:
     * si Proppit ya la tiene, responde 409 con el id y se actualiza ese.
     */
    public function saveListing(array $payload, string $token, ?string $id = null): array
    {
        $result = $id ? $this->updateListing($id, $payload, $token) : null;
        if (! $result || $this->isMissing($result)) {
            $id = null;
            $result = $this->request('POST', $this->listingUrl(), ['json' => $payload, 'token' => $token]);
            if (($result['status'] ?? null) === 409
                && preg_match('/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/i', (string) data_get($result, 'data.body.error'), $match)) {
                $id = $match[0];
                $result = $this->updateListing($id, $payload, $token);
            }
        }
        $result['listing_id'] = data_get($result, 'data.id') ?: $id;
        $result['created'] = ($result['ok'] ?? false) && ($result['status'] ?? null) === 201;

        return $result;
    }

    protected function updateListing(string $id, array $payload, string $token): array
    {
        return $this->request('PUT', $this->listingUrl($id), ['json' => $payload, 'token' => $token]);
    }

    /** Consulta un anuncio por su id; si no se conoce o cambió, por su referencia. */
    public function findListing(string $referenceId, string $token, ?string $id = null): array
    {
        if ($id) {
            $result = $this->request('GET', $this->listingUrl($id), ['token' => $token]);
            if (! $this->isMissing($result)) {
                return $result + ['listing_id' => $id];
            }
        }
        $result = $this->request('GET', $this->countryPath('/ads/'.rawurlencode($referenceId)), [
            'query' => ['externalId' => config('portals.proppit.publisher_external_id')],
            'token' => $token,
        ]);

        return $result + ['listing_id' => data_get($result, 'data.id')];
    }

    /** Lo que se ve en los portales: published, hidden (guardado sin mostrarse), processing, missing o unknown. */
    public static function visibility(array $result): string
    {
        $error = strtolower((string) data_get($result, 'data.body.error'));
        if (str_contains($error, 'not processed yet')) {
            return 'processing';
        }
        if (in_array((int) ($result['status'] ?? 0), [404, 410], true)) {
            return 'missing';
        }
        $data = data_get($result, 'data.data', data_get($result, 'data'));
        if (! ($result['ok'] ?? false) || (int) ($result['status'] ?? 200) >= 300 || ! is_array($data)) {
            return 'unknown';
        }
        $state = strtolower((string) (is_scalar($data['status'] ?? null) ? $data['status'] : ''));

        return match (true) {
            $state === 'unpublished' => 'hidden',
            ($data['active'] ?? null) === false, in_array($state, ['inactive', 'paused', 'deleted', 'closed', 'disabled'], true) => 'missing',
            default => 'published',
        };
    }

    /**
     * Consulta muchos anuncios a la vez, con las referencias como claves. Los que tienen id van por la ruta nueva;
     * los que no, o los que ya no están con ese id, por su referencia.
     */
    public function getAds(array $referenceIds, string $token, int $concurrency = 8, array $listingIds = []): array
    {
        $referenceIds = collect($referenceIds)
            ->map(fn ($referenceId) => trim((string) $referenceId))
            ->filter()
            ->unique()
            ->values();
        $byId = $referenceIds->filter(fn (string $reference) => ! empty($listingIds[$reference]))
            ->mapWithKeys(fn (string $reference) => [$reference => ['url' => $this->absolute($this->listingUrl($listingIds[$reference])), 'query' => []]])->all();
        $results = $this->pool($byId, $token, $concurrency);
        $byReference = $referenceIds->filter(fn (string $reference) => ! isset($results[$reference]) || $this->isMissing($results[$reference]))
            ->mapWithKeys(fn (string $reference) => [$reference => [
                'url' => $this->absolute($this->countryPath('/ads/'.rawurlencode($reference))),
                'query' => ['externalId' => config('portals.proppit.publisher_external_id')],
            ]])->all();
        $results = array_replace($results, $this->pool($byReference, $token, $concurrency));

        return $referenceIds
            ->mapWithKeys(fn (string $referenceId) => [$referenceId => $results[$referenceId] ?? [
                'ok' => false,
                'status' => 502,
                'data' => ['error' => 'La consulta no devolvió respuesta.'],
            ]])
            ->all();
    }

    protected function pool(array $targets, string $token, int $concurrency): array
    {
        $results = [];
        $requests = function () use ($targets, $token) {
            foreach ($targets as $key => $target) {
                yield $key => fn () => $this->http->requestAsync('GET', $target['url'], [
                    'headers' => [
                        'Accept' => 'application/json',
                        'Content-Type' => 'application/json',
                        'Authorization' => 'Bearer '.$token,
                    ],
                    'query' => $target['query'],
                    'timeout' => 45,
                ]);
            }
        };
        (new Pool($this->http, $requests(), [
            'concurrency' => min(12, max(1, $concurrency)),
            'fulfilled' => function (ResponseInterface $response, string|int $key) use (&$results): void {
                $body = (string) $response->getBody();
                $results[$key] = [
                    'ok' => true,
                    'status' => $response->getStatusCode(),
                    'data' => $body !== '' ? json_decode($body, true) : ['ok' => true],
                ];
            },
            'rejected' => function (Throwable $exception, string|int $key) use (&$results): void {
                $response = method_exists($exception, 'getResponse') ? $exception->getResponse() : null;
                $body = $response ? (string) $response->getBody() : null;
                $results[$key] = [
                    'ok' => false,
                    'status' => $response?->getStatusCode(),
                    'data' => [
                        'error' => $exception->getMessage(),
                        'body' => $body ? (json_decode($body, true) ?? $body) : null,
                    ],
                ];
            },
        ]))->promise()->wait();

        return $results;
    }

    /** Retira el anuncio. Solo se da por ausente cuando tampoco aparece por su referencia con otro id. */
    public function deleteListing(string $referenceId, string $token, ?string $id = null): array
    {
        if ($id) {
            $result = $this->request('DELETE', $this->listingUrl($id), ['token' => $token]);
            if (! $this->isMissing($result)) {
                return $result;
            }
        }
        $current = $this->findListing($referenceId, $token);
        $currentId = data_get($current, 'listing_id');
        if (($current['ok'] ?? false) && is_string($currentId) && $currentId !== $id) {
            return $this->request('DELETE', $this->listingUrl($currentId), ['token' => $token]);
        }
        // Un 404 distinto (publisher o ruta) y las fallas de acceso siguen siendo errores.
        if ($this->isMissing($current)) {
            $current['ok'] = true;
            $current['already_absent'] = true;
        } elseif ($current['ok'] ?? false) {
            return ['ok' => false, 'status' => 409, 'data' => ['error' => 'Proppit no permitió identificar el anuncio que se debe retirar.']];
        }

        return $current;
    }

    protected function isMissing(array $result): bool
    {
        return ($result['status'] ?? null) === 404
            && in_array(data_get($result, 'data.body.error'), ['Ad not found', 'Listing not found'], true);
    }

    protected function listingUrl(?string $id = null): string
    {
        $base = rtrim((string) (config('portals.proppit.listings_url')
            ?: preg_replace('~/api/v2/?$~', '', (string) config('portals.proppit.api_url')).'/api/proppit/listings'), '/');

        return $id === null ? $base : $base.'/'.rawurlencode($id);
    }

    protected function absolute(string $path): string
    {
        return str_starts_with($path, 'http') ? $path : rtrim((string) config('portals.proppit.api_url'), '/').$path;
    }

    public function propertyTypes(string $token): array
    {
        return $this->request('GET', $this->countryPath('/property-types'), [
            'token' => $token,
        ]);
    }

    public function getPublisher(string $externalId, string $token): array
    {
        return $this->request('GET', $this->countryPath('/publishers/' . rawurlencode($externalId)), [
            'token' => $token,
        ]);
    }

    public function createPublisher(array $payload, string $token): array
    {
        return $this->request('POST', $this->countryPath('/publishers'), [
            'json' => $payload,
            'token' => $token,
        ]);
    }

    /**
     * Referencias superdestacadas ahora en Proppit, según su API para CRM (solo consulta: activar se hace en su web).
     * Lanza un error si no se pudo leer la lista completa: una lista a medias quitaría marcas que siguen vigentes.
     *
     * @return array<int, string>
     */
    public function superboosted(): array
    {
        $base = rtrim((string) config('portals.proppit.crms.url'), '/');
        $login = $this->request('POST', $base.'/token', ['auth' => false, 'form' => [
            'client_id' => config('portals.proppit.crms.client_id'), 'client_secret' => config('portals.proppit.crms.client_secret'),
        ]]);
        $token = data_get($login, 'data.access_token');
        if (! ($login['ok'] ?? false) || ! is_string($token) || $token === '') {
            throw new RuntimeException('Proppit no aceptó las credenciales de su API para CRM (respuesta '.($login['status'] ?? 'sin conexión').'). Se piden a crms@lifullconnect.com.');
        }
        $publisher = trim((string) config('portals.proppit.publisher_external_id'));
        [$codes, $offset, $total] = [[], 0, null];
        do {
            $page = $this->request('GET', $base.'/listings', ['token' => $token, 'query' => ['boosting' => 'superboosted', 'status' => 'published', 'limit' => 100, 'offset' => $offset]]);
            $rows = data_get($page, 'data.listings');
            $total = data_get($page, 'data.page.total');
            if (! ($page['ok'] ?? false) || ! is_array($rows) || ! is_int($total)) {
                throw new RuntimeException('Proppit no entregó la lista completa de superdestacados.');
            }
            foreach ($rows as $row) {
                $owner = trim((string) data_get($row, 'publisher.externalId'));
                if (($row['boosting'] ?? null) === 'superboosted' && ($publisher === '' || $owner === '' || $owner === $publisher)) {
                    $codes[] = trim((string) ($row['referenceId'] ?? ''));
                }
            }
            $offset += count($rows);
        } while ($rows !== [] && $offset < $total);
        if ($offset < $total) {
            throw new RuntimeException('Proppit no entregó la lista completa de superdestacados.');
        }

        return array_values(array_unique(array_filter($codes)));
    }

    protected function countryPath(string $suffix): string
    {
        return '/proppit/' . rawurlencode(strtoupper((string) config('portals.proppit.country', 'CO'))) . $suffix;
    }

    protected function request(string $method, string $path, array $options = []): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ];

        if (($options['auth'] ?? true) !== false) {
            $headers['Authorization'] = 'Bearer ' . ($options['token'] ?? '');
        }

        try {
            $requestOptions = [
                'headers' => $headers,
                'query' => $options['query'] ?? [],
                'timeout' => 45,
            ];
            if (array_key_exists('json', $options)) {
                $requestOptions['json'] = $options['json'];
            }
            if (array_key_exists('form', $options)) {
                unset($requestOptions['headers']['Content-Type']);
                $requestOptions['form_params'] = $options['form'];
            }

            $response = $this->http->request($method, $this->absolute($path), $requestOptions);

            $body = (string) $response->getBody();

            return [
                'ok' => true,
                'status' => $response->getStatusCode(),
                'data' => $body !== '' ? json_decode($body, true) : ['ok' => true],
            ];
        } catch (RequestException $e) {
            Log::warning('Proppit request failed', ['path' => $path, 'err' => $e->getMessage()]);

            return ['ok' => false, 'status' => $e->getResponse()?->getStatusCode(), 'data' => $this->errorData($e)];
        } catch (GuzzleException $e) {
            Log::warning('Proppit request failed', ['path' => $path, 'err' => $e->getMessage()]);

            return ['ok' => false, 'data' => ['error' => $e->getMessage()]];
        }
    }

    protected function errorData(RequestException $e): array
    {
        $body = $e->getResponse() ? (string) $e->getResponse()->getBody() : null;
        $json = $body ? json_decode($body, true) : null;

        return [
            'error' => $e->getMessage(),
            'status' => $e->getResponse()?->getStatusCode(),
            'body' => $json ?? $body,
        ];
    }
}
