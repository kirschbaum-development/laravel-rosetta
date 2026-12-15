<?php

namespace Tests\Feature;

use App\Jobs\FindDuplicateContacts;
use Illuminate\Support\Facades\DB;
use Rosetta\Facades\Rosetta;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.crm' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $this->artisan('migrate', ['--database' => 'crm', '--path' => 'database/migrations/2026_12_07_000001_create_crm_tables.php'])->assertSuccessful();
    }

    public function test_each_button_sends_the_new_run_to_its_worker(): void
    {
        $page = $this->get('/')->assertOk();
        foreach (['php', 'go', 'rust'] as $index => $engine) {
            Rosetta::fake();
            $page->assertSee('value="'.$engine.'"', false);
            $this->post('/duplicates', ['engine' => $engine])->assertRedirect();
            $this->assertDatabaseHas('dedupe_runs', ['id' => $index + 1, 'engine' => $engine], 'crm');
            Rosetta::assertDispatchedOn($engine, FindDuplicateContacts::class);
            Rosetta::assertDispatchedWithPayload(FindDuplicateContacts::class, ['run_id' => $index + 1]);
        }

        $this->postJson('/duplicates', ['engine' => 'other'])->assertUnprocessable();
        $this->assertDatabaseCount('dedupe_runs', 3, 'crm');
    }

    public function test_clear_protects_active_runs_and_never_reuses_run_ids(): void
    {
        $db = DB::connection('crm');
        $finished = $this->finishedRun('php', 100);
        $db->table('duplicate_pairs')->insert([
            'dedupe_run_id' => $finished, 'contact_id' => 1, 'duplicate_id' => 2, 'score' => 0.95,
        ]);
        Rosetta::fake();
        $this->post('/duplicates', ['engine' => 'go'])->assertRedirect();
        $active = $db->table('dedupe_runs')->max('id');

        foreach (['queued', 'running'] as $status) {
            $db->table('dedupe_runs')->where('id', $active)->update(['status' => $status]);
            $this->postJson('/duplicates/clear')->assertConflict();
            $this->assertDatabaseCount('dedupe_runs', 2, 'crm');
            $this->assertDatabaseCount('duplicate_pairs', 1, 'crm');
        }

        $db->table('dedupe_runs')->where('id', $active)->update(['status' => 'failed']);
        $this->postJson('/duplicates/clear')->assertRedirect();
        $this->assertDatabaseCount('dedupe_runs', 0, 'crm');
        $this->assertDatabaseCount('duplicate_pairs', 0, 'crm');
        $this->post('/duplicates', ['engine' => 'rust'])->assertRedirect();
        $this->assertGreaterThan($active, $db->table('dedupe_runs')->value('id'));
    }

    public function test_comparison_requires_matching_results_and_measurable_times(): void
    {
        $this->finishedRun('php', 100);
        $this->getJson('/duplicates/state')->assertOk()->assertJsonPath('comparison', null);
        $this->finishedRun('go', 40);
        $this->assertStringContainsString('2.5× as long as Go', $this->getJson('/duplicates/state')->assertOk()->json('comparison'));

        $id = $this->finishedRun('rust', 200);
        $this->assertStringContainsString('0.5× as long as Rust', $this->getJson('/duplicates/state')->json('comparison'));

        $run = DB::connection('crm')->table('dedupe_runs')->where('id', $id);
        foreach (['checksum', 'duplicates', 'compared', 'contacts', 'threshold', 'compute_ms'] as $field) {
            $original = $run->value($field);
            $run->update([$field => 0]);
            $this->assertStringStartsWith('No comparison:', $this->getJson('/duplicates/state')->assertOk()->json('comparison'), $field);
            $run->update([$field => $original]);
        }
    }

    private function finishedRun(string $engine, int $milliseconds): int
    {
        return DB::connection('crm')->table('dedupe_runs')->insertGetId([
            'engine' => $engine, 'status' => 'finished', 'threshold' => 0.93, 'queued_at' => now(),
            'started_at' => now(), 'finished_at' => now(), 'compute_ms' => $milliseconds,
            'contacts' => 3, 'compared' => 3, 'duplicates' => 1, 'checksum' => 9,
        ]);
    }
}
