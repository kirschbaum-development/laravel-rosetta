<?php

namespace Tests\Feature;

use App\Jobs\FindDuplicateContacts;
use Rosetta\Facades\Rosetta;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    public function test_each_button_sends_the_new_run_to_its_worker(): void
    {
        config(['database.connections.crm' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        $this->artisan('migrate', ['--database' => 'crm', '--path' => 'database/migrations/2026_12_07_000001_create_crm_tables.php']);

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
}
