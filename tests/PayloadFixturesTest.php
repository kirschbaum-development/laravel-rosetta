<?php

namespace Rosetta\Tests;

use PHPUnit\Framework\AssertionFailedError;
use Rosetta\Testing\PayloadFixtures;
use Rosetta\Tests\Fixtures\Data\Address;
use Rosetta\Tests\Fixtures\Data\Channel;
use Rosetta\Tests\Fixtures\Jobs\SyncContact;
use Rosetta\Tests\Fixtures\Jobs\TallyWords;
use RuntimeException;

class PayloadFixturesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/rosetta-fixtures-'.bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob("{$this->dir}/*") ?: []);
        @rmdir($this->dir);

        parent::tearDown();
    }

    public function test_a_missing_fixture_is_written_for_review_and_the_test_fails(): void
    {
        $path = "{$this->dir}/sync-contact.json";

        try {
            PayloadFixtures::assertMatches($this->job(), $path);
            $this->fail('The first run should fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("Wrote the payload fixture {$path}. Review it, commit it, and run the test again", $e->getMessage());
        }

        $this->assertSame(<<<'JSON'
            {
                "version": 1,
                "job": "sync-contact",
                "data": {
                    "contact_id": 7,
                    "channel": "phone",
                    "address": {
                        "city": "Porto Alegre",
                        "postal_code": null
                    },
                    "since": null,
                    "tags": [
                        "vip"
                    ],
                    "score": 0.5,
                    "force": false
                }
            }

            JSON, file_get_contents($path));

        // The second run passes, and doesn't touch the file.
        $before = filemtime($path);
        PayloadFixtures::assertMatches($this->job(), $path);
        $this->assertSame($before, filemtime($path));
    }

    public function test_a_payload_that_changed_fails_and_keeps_the_fixture(): void
    {
        $path = "{$this->dir}/sync-contact.json";
        @mkdir($this->dir);
        file_put_contents($path, PayloadFixtures::fixture($this->job()));

        try {
            PayloadFixtures::assertMatches(new SyncContact(contactId: 8, channel: Channel::Phone, address: new Address('Porto Alegre'), tags: ['vip']), $path);
            $this->fail('A changed payload should fail.');
        } catch (AssertionFailedError $e) {
            $this->assertStringContainsString("The payload of [sync-contact] doesn't match the fixture", $e->getMessage());
        }

        $this->assertStringContainsString('"contact_id": 7', (string) file_get_contents($path));
    }

    public function test_key_order_in_the_fixture_doesnt_matter(): void
    {
        $path = "{$this->dir}/tally-words.json";
        @mkdir($this->dir);
        file_put_contents($path, '{"data": {"weight": 2.0, "text": "a b"}, "job": "tally-words", "version": 1}');

        PayloadFixtures::assertMatches(new TallyWords('a b', 2.0), $path);
    }

    public function test_older_fixtures_check_that_php_still_reads_them(): void
    {
        $path = "{$this->dir}/tally-words-v1.json";
        @mkdir($this->dir);
        file_put_contents($path, '{"version": 1, "job": "tally-words", "data": {"text": "an older payload, before weight"}}');

        $job = TallyWords::fromPayload(PayloadFixtures::data($path));

        $this->assertSame(1.0, $job->weight);
    }

    public function test_data_refuses_files_that_arent_fixtures(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("isn't a payload fixture");

        PayloadFixtures::data("{$this->dir}/missing.json");
    }

    private function job(): SyncContact
    {
        return new SyncContact(contactId: 7, channel: Channel::Phone, address: new Address('Porto Alegre'), tags: ['vip']);
    }
}
