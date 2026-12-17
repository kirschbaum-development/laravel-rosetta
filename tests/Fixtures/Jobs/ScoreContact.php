<?php

namespace Rosetta\Tests\Fixtures\Jobs;

use Illuminate\Support\Facades\DB;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Rosetta\Tests\Fixtures\Data\Address;
use Rosetta\Tests\Fixtures\Data\Channel;
use Rosetta\Tests\Fixtures\Support\Scorer;
use Throwable;

/**
 * A portable job with logic to port: rosetta:port's fixture.
 */
final class ScoreContact implements PortableJob
{
    use Portable;

    public string $queue = 'go';

    public int $tries = 3;

    public int $timeout = 120;

    /** @var list<int> */
    public array $backoff = [5, 30];

    public function __construct(
        public readonly int $contactId,
        public readonly Channel $channel,
        public readonly ?Address $address = null,
        public readonly float $weight = 1.5,
    ) {}

    public function handle(Scorer $scorer): void
    {
        $db = DB::connection('testing');
        $name = (string) $db->table('people')->where('id', $this->contactId)->value('name');

        $db->table('scores')->insert(['person_id' => $this->contactId, 'score' => $scorer->score($name) * $this->weight]);
    }

    public function failed(?Throwable $exception): void
    {
        DB::connection('testing')->table('scores')->where('person_id', $this->contactId)->delete();
    }
}
