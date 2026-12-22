<?php

namespace Tests\Feature;

use App\Services\Portals\PortalHealth;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Tests\TestCase;

class PortalHealthTest extends TestCase
{
    public function test_tasks_report_their_last_run_and_turn_late(): void
    {
        config(['portals.fincaraiz.highlights.auto' => false]);
        $task = Schedule::command('fincaraiz:auto-sync');
        $task->exitCode = 1;
        event(new ScheduledTaskFinished($task, 12.4));
        event(new ScheduledTaskFinished(Schedule::command('inspire'), 1));

        $tasks = fn () => collect(app(PortalHealth::class)->summary()['tasks'])->keyBy('command');
        $this->assertSame('with_errors', $tasks()['fincaraiz:auto-sync']['status']);
        $this->assertSame(12, $tasks()['fincaraiz:auto-sync']['seconds']);
        $this->assertSame('off', $tasks()['portals:highlights']['status']);
        $this->assertSame('unknown', $tasks()['proppit:auto-sync']['status']);
        $this->assertNull(Cache::get('portal-task:inspire'));
        $this->travel(46)->minutes();
        $this->assertSame('late', $tasks()['fincaraiz:auto-sync']['status']);
    }

    public function test_portals_keep_the_last_valid_reading_and_show_the_failure_and_the_copies(): void
    {
        config(['portals.ciencuadras.environment' => 'production']);
        (require database_path('migrations/2026_12_21_000001_create_portal_catalog_reading_tables.php'))->up();
        (require database_path('migrations/2026_12_21_000002_create_portal_highlight_orders_table.php'))->up();
        $environment = \App\Models\PropertySyncStatus::environmentFor('ciencuadras');
        $base = ['portal' => 'ciencuadras', 'environment' => $environment];
        DB::table('portal_catalog_readings')->insert($base + ['status' => 'ok', 'listings' => 3, 'finished_at' => now()->subHours(2)]);
        DB::table('portal_catalog_readings')->insert($base + ['status' => 'error', 'error' => 'No respondió.', 'finished_at' => now()]);
        foreach ([['a', '10', true], ['b', '10', true], ['c', '11', true], ['d', '11', false]] as [$reference, $code, $active]) {
            DB::table('portal_catalog_listings')->insert($base + ['reference' => $reference, 'code' => $code, 'active' => $active]);
        }
        DB::table('portal_highlight_orders')->insert(['request_id' => 1, 'code' => '10', 'market' => 'finca_raiz_gold', 'status' => 'review', 'message' => 'Revisar', 'updated_at' => now()]);

        $summary = app(PortalHealth::class)->summary();
        $portal = collect($summary['portals'])->firstWhere('portal', 'ciencuadras');
        $this->assertSame([3, 'No respondió.', 1, false], [$portal['listings'], $portal['last_error'], $portal['copies'], $portal['stale']]);
        $this->assertTrue(collect($summary['portals'])->firstWhere('portal', 'proppit')['stale']);
        $this->assertSame('Revisar', $summary['highlights']['attention'][0]['message']);
    }
}
