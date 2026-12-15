<?php

namespace Tests\Unit;

use App\Jobs\FindDuplicateContacts;
use Rosetta\Facades\Rosetta;
use Rosetta\Testing\PayloadFixtures;
use Tests\TestCase;

class FindDuplicateContactsPayloadTest extends TestCase
{
    public function test_the_payload_matches_the_reviewed_fixture(): void
    {
        // The Go app's tests read the same file (apps/go/jobs/find_duplicate_contacts_test.go).
        PayloadFixtures::assertMatches(new FindDuplicateContacts(runId: 42), base_path('tests/rosetta/find-duplicate-contacts.json'));
    }

    public function test_it_is_dispatched_to_the_go_queue_as_json(): void
    {
        Rosetta::fake();

        FindDuplicateContacts::dispatch(42);

        Rosetta::assertDispatchedOn('go', FindDuplicateContacts::class);
        Rosetta::assertDispatchedWithPayload(FindDuplicateContacts::class, ['run_id' => 42]);
    }
}
