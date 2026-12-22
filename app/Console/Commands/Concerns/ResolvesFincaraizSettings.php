<?php

namespace App\Console\Commands\Concerns;

use App\Http\Controllers\Portal\FincaraizController;
use App\Models\Integration;
use App\Models\PortalCredential;
use Illuminate\Http\Request;

/** Los ajustes de Fincaraíz guardados en el panel, para las tareas automáticas. */
trait ResolvesFincaraizSettings
{
    /** null si falta la API key o el Client ID. */
    protected function fincaraizSettings(): ?array
    {
        $integration = Integration::where('slug', 'fincaraiz')->first();
        $credentials = PortalCredential::query()->where('integration_id', $integration?->id)->with('user')->latest('updated_at')->get();
        $credential = $credentials->first(fn (PortalCredential $item) => (bool) data_get($item->data, 'auto_sync')) ?? $credentials->first();
        $request = Request::create('/console/portals/fincaraiz', 'POST');
        $request->setUserResolver(fn () => $credential?->user);
        $settings = app(FincaraizController::class)->settings($request);

        return trim((string) ($settings['api_key'] ?? '')) && trim((string) ($settings['client_id'] ?? '')) ? $settings : null;
    }
}
