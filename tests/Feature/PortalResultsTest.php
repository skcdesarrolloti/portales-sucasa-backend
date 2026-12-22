<?php

namespace Tests\Feature;

use App\Services\Portals\PortalResults;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PortalResultsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Schema::create('integrations', function (Blueprint $table): void {
            $table->id(); $table->string('name'); $table->string('slug'); $table->timestamps();
        });
        Schema::create('properties', function (Blueprint $table): void {
            $table->id(); $table->string('code'); $table->string('title')->nullable(); $table->timestamps(); $table->softDeletes();
        });
        Schema::create('property_sync_statuses', function (Blueprint $table): void {
            $table->id(); $table->unsignedBigInteger('property_id'); $table->unsignedBigInteger('integration_id');
            $table->string('external_id')->nullable(); $table->string('external_url')->nullable(); $table->timestamps();
        });
        (require database_path('migrations/2026_12_21_000003_create_portal_results_tables.php'))->up();
        DB::table('integrations')->insert([['id' => 1, 'name' => 'FR', 'slug' => 'fincaraiz'], ['id' => 2, 'name' => 'CC', 'slug' => 'ciencuadras']]);
        DB::table('properties')->insert([['id' => 1, 'code' => '85473'], ['id' => 2, 'code' => '90001']]);
        DB::table('property_sync_statuses')->insert(['property_id' => 2, 'integration_id' => 1, 'external_id' => 'uuid-1', 'external_url' => 'https://www.fincaraiz.com.co/detalle/194464233']);
    }

    public function test_leads_are_linked_deduplicated_and_never_keep_personal_data(): void
    {
        $results = app(PortalResults::class);
        $ana = ['date' => '2026-12-03 10:00:00', 'reference' => '194464233', 'channel' => 'Whatsapp', 'phone' => '+57 300 111 2233', 'email' => 'ana@example.com'];
        $this->assertSame(['received' => 2, 'new' => 2, 'repeated' => 0, 'unlinked' => 1],
            $results->import('fincaraiz', [$ana, ['date' => '2026-12-04 09:00:00', 'reference' => '999999', 'email' => 'luis@example.com']]));
        $this->assertSame(0, $results->import('fincaraiz', [$ana])['new']);
        $results->import('ciencuadras', [
            ['date' => '2026-11-30 08:00:00', 'reference' => '22130-85473', 'phone' => '3001112233'],
            ['date' => '2026-12-05 08:00:00', 'reference' => '22130-85473', 'phone' => '3001112233'],
        ]);
        $this->assertSame(['85473', '90001'], DB::table('portal_leads')->whereNotNull('code')->distinct()->orderBy('code')->pluck('code')->all());
        $stored = json_encode(DB::table('portal_leads')->get());
        foreach (['3001112233', 'ana@example.com', 'luis@example.com'] as $personal) {
            $this->assertStringNotContainsString($personal, $stored);
        }

        $results->saveMonth('fincaraiz', '2026-12', ['visits' => 18124, 'contacts' => 458, 'cost' => 916000]);
        $summary = $results->summary('2026-12', '2026-12');
        $portals = collect($summary['portals'])->keyBy('portal');
        $this->assertSame([2, 1], [$summary['people'], $summary['shared_people']]);
        // Ana escribió primero por Ciencuadras en noviembre: en diciembre no es un origen nuevo de nadie.
        $this->assertSame([1, 0], [$portals['fincaraiz']['first_origin'], $portals['ciencuadras']['first_origin']]);
        $this->assertSame([18124, 458, 2, 2000], [$portals['fincaraiz']['visits'], $portals['fincaraiz']['contacts'], $portals['fincaraiz']['imported'], $portals['fincaraiz']['cost_per_contact']]);
        $this->assertNull($portals['proppit']['contacts'], 'Sin datos no es cero.');
        $this->assertSame(2, count($summary['properties']));
    }
}
