<?php

namespace App\Jobs;

use App\Crm\DuplicateFinder;
use Illuminate\Support\Facades\DB;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Throwable;

/**
 * Finds duplicate contacts: compares every contact with every other contact
 * that starts with the same letter, using Jaro-Winkler similarity on the name.
 *
 * Go is the default. The dashboard overrides the queue to compare the Go
 * and Rust ports with this PHP implementation on the same contacts.
 */
class FindDuplicateContacts implements PortableJob
{
    use Portable;

    public string $queue = 'go';

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public int $runId) {}

    public function handle(DuplicateFinder $finder): void
    {
        $db = DB::connection('crm');
        $run = $db->table('dedupe_runs')->where('id', $this->runId);

        if (! (clone $run)->where('status', 'queued')->update(['status' => 'running', 'started_at' => now()])) {
            return;
        }
        $threshold = (float) $run->value('threshold');

        $start = hrtime(true);
        $names = $db->table('contacts')->orderBy('id')->pluck('normalized_name', 'id')->all();
        $loaded = hrtime(true);

        $result = $finder->find($names, $threshold);
        $computed = hrtime(true);

        $result->store($db, $this->runId);
        $written = hrtime(true);

        $run->update([
            'status' => 'finished',
            'contacts' => $result->contacts,
            'compared' => $result->compared,
            'duplicates' => $result->duplicates(),
            'checksum' => $result->checksum,
            'load_ms' => intdiv($loaded - $start, 1_000_000),
            'compute_ms' => intdiv($computed - $loaded, 1_000_000),
            'write_ms' => intdiv($written - $computed, 1_000_000),
            'finished_at' => now(),
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        DB::connection('crm')->table('dedupe_runs')->where('id', $this->runId)->update([
            'status' => 'failed',
            'error' => $exception?->getMessage(),
            'finished_at' => now(),
        ]);
    }
}
