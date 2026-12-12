<?php

namespace Rosetta\Testing;

use PHPUnit\Framework\Assert as PHPUnit;
use Rosetta\Contracts\PortableJob;
use Rosetta\Payload;
use RuntimeException;

/**
 * Payload fixtures: reviewed JSON files that pin what PHP sends for a job,
 * so the Go or Rust app can test that it reads the same thing.
 *
 *   PayloadFixtures::assertMatches(
 *       new FindDuplicateContacts(runId: 42),
 *       base_path('tests/rosetta/find-duplicate-contacts.json'),
 *   );
 *
 * A fixture holds the payload without the parts that change on every
 * dispatch (its ID and dispatch time):
 *
 *   {"version": 1, "job": "find-duplicate-contacts", "data": {"run_id": 42}}
 *
 * When the file doesn't exist, assertMatches() writes it and fails, so a
 * person reviews and commits it. It never rewrites an existing fixture: when
 * the payload changes on purpose, delete the file and run the test again.
 * Keep the old fixture under another name while jobs in the old shape can
 * still be on a queue.
 */
final class PayloadFixtures
{
    /**
     * Assert the job's payload is exactly the fixture's.
     */
    public static function assertMatches(PortableJob $job, string $path): void
    {
        $actual = self::fixture($job);

        if (! is_file($path)) {
            self::write($path, $actual);

            PHPUnit::fail("Wrote the payload fixture {$path}. Review it, commit it, and run the test again:\n\n{$actual}");
        }

        PHPUnit::assertSame(
            Json::canonical(json_decode((string) file_get_contents($path))),
            Json::canonical(json_decode($actual)),
            "The payload of [{$job::jobName()}] doesn't match the fixture {$path}. If the change is intended, keep the old fixture under another name while old payloads can still be queued, delete this one, and run the test again to write the new one.",
        );
    }

    /**
     * The job's fixture JSON: its payload without the ID and dispatch time.
     */
    public static function fixture(PortableJob $job): string
    {
        $payload = json_decode(Payload::make($job::jobName(), $job->toPayload())->encode());

        return Json::encode((object) [
            'version' => $payload->version,
            'job' => $payload->job,
            'data' => $payload->data,
        ])."\n";
    }

    /**
     * Read a fixture's data, to check that this app still reads payloads in
     * an older shape:
     *
     *   $job = FindDuplicateContacts::fromPayload(PayloadFixtures::data('tests/rosetta/v1.json'));
     *
     * @return array<string, mixed>
     */
    public static function data(string $path): array
    {
        $fixture = json_decode((string) @file_get_contents($path), true);

        if (! is_array($fixture) || ! is_array($fixture['data'] ?? null)) {
            throw new RuntimeException("{$path} isn't a payload fixture: a JSON object with \"version\", \"job\" and \"data\".");
        }

        return $fixture['data'];
    }

    private static function write(string $path, string $json): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0755, true);
        }

        file_put_contents($path, $json);
    }
}
