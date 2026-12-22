<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portals\PortalContracts;
use App\Services\Portals\PortalResults;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PortalContractsController extends Controller
{
    public function __construct(protected PortalContracts $contracts) {}

    public function index(): JsonResponse
    {
        $this->ensureReady();

        return response()->json(['Datos' => ['contracts' => $this->contracts->list(), 'products' => PortalContracts::products()]]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        return $this->save($request, $id);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $this->ensureReady();
        abort_unless($this->contracts->archive($id, (string) $request->user()?->name), 404, 'El contrato no existe o ya se quitó.');

        return response()->json(['Datos' => ['archived' => true]]);
    }

    private function save(Request $request, ?int $id = null): JsonResponse
    {
        $this->ensureReady();
        $data = $request->validate([
            'portal' => ['required', Rule::in(array_keys(PortalResults::PORTALS))],
            'name' => ['required', 'string', 'max:120'],
            'account' => ['nullable', 'string', 'max:120'],
            'starts_on' => ['nullable', 'date_format:Y-m-d'],
            'ends_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:starts_on'],
            'cost' => ['nullable', 'integer', 'min:0', 'max:100000000000'],
            'billing' => ['required', Rule::in(['total', 'month'])],
            'evidence' => ['nullable', 'string', 'max:250'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1', 'max:12'],
            'items.*.product' => ['required', 'string', 'max:60'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.cycle' => ['required', Rule::in(PortalContracts::CYCLES)],
            'items.*.used' => ['nullable', 'integer', 'min:0', 'max:1000000'],
        ]);

        return response()->json(['Datos' => $this->contracts->save($data, (string) $request->user()?->name, $id)]);
    }

    private function ensureReady(): void
    {
        abort_unless($this->contracts->ready(), 503, 'Falta crear la tabla de contratos en el servidor (migración 2026_12_22_000001).');
    }
}
