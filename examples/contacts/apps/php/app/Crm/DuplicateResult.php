<?php

namespace App\Crm;

use Illuminate\Database\ConnectionInterface;

/**
 * The pairs a duplicate search found. Pairs are kept in three flat arrays,
 * which PHP stores far more compactly than one small array per pair.
 */
final class DuplicateResult
{
    public int $compared = 0;

    public int $checksum = 0;

    /** @var list<int> */
    private array $contactIds = [];

    /** @var list<int> */
    private array $duplicateIds = [];

    /** @var list<float> */
    private array $scores = [];

    public function __construct(public readonly int $contacts) {}

    public function add(int $contactId, int $duplicateId, float $score): void
    {
        $this->contactIds[] = $contactId;
        $this->duplicateIds[] = $duplicateId;
        $this->scores[] = $score;
        $this->checksum = ($this->checksum * 31 + $contactId * 7 + $duplicateId) % 1000000007;
    }

    public function duplicates(): int
    {
        return count($this->scores);
    }

    /**
     * Store the pairs for a run, a thousand rows per insert.
     */
    public function store(ConnectionInterface $db, int $runId): void
    {
        $rows = [];

        foreach ($this->scores as $i => $score) {
            $rows[] = ['dedupe_run_id' => $runId, 'contact_id' => $this->contactIds[$i], 'duplicate_id' => $this->duplicateIds[$i], 'score' => $score];

            if (count($rows) === 1000) {
                $db->table('duplicate_pairs')->insert($rows);
                $rows = [];
            }
        }

        if ($rows !== []) {
            $db->table('duplicate_pairs')->insert($rows);
        }
    }
}
