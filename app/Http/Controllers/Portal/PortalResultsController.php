<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portals\PortalResults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PortalResultsController extends Controller
{
    public function __construct(protected PortalResults $results) {}

    public function index(Request $request): JsonResponse
    {
        $this->ensureReady();
        $data = $request->validate(['from' => ['required', 'date_format:Y-m'], 'to' => ['required', 'date_format:Y-m', 'after_or_equal:from']]);

        return response()->json(['Datos' => $this->results->summary($data['from'], $data['to'])]);
    }

    public function import(Request $request): JsonResponse
    {
        $this->ensureReady();
        $data = $request->validate([
            'portal' => ['required', Rule::in(array_keys(PortalResults::PORTALS))],
            'rows' => ['required', 'array', 'min:1', 'max:1000'],
            'rows.*.date' => ['required', 'date_format:Y-m-d H:i:s'],
            'rows.*.reference' => ['nullable', 'string', 'max:150'],
            'rows.*.channel' => ['nullable', 'string', 'max:60'],
            'rows.*.phone' => ['nullable', 'string', 'max:60'],
            'rows.*.email' => ['nullable', 'string', 'max:200'],
        ]);

        return response()->json(['Datos' => $this->results->import($data['portal'], $data['rows'])]);
    }

    public function saveMonth(Request $request): JsonResponse
    {
        $this->ensureReady();
        $data = $request->validate([
            'portal' => ['required', Rule::in(array_keys(PortalResults::PORTALS))],
            'month' => ['required', 'date_format:Y-m'],
            'impressions' => ['nullable', 'integer', 'min:0'],
            'visits' => ['nullable', 'integer', 'min:0'],
            'contacts' => ['nullable', 'integer', 'min:0'],
            'cost' => ['nullable', 'integer', 'min:0'],
        ]);
        // Un campo vacío no borra lo que ya se había guardado.
        $values = array_filter(array_diff_key($data, ['portal' => 1, 'month' => 1]), fn ($value) => $value !== null);
        abort_if($values === [], 422, 'Escribe al menos una cifra.');
        $this->results->saveMonth($data['portal'], $data['month'], $values);

        return response()->json(['Datos' => ['saved' => true]]);
    }

    private function ensureReady(): void
    {
        abort_unless($this->results->ready(), 503, 'Falta crear las tablas de resultados en el servidor (migración 2026_12_21_000003).');
    }
}
