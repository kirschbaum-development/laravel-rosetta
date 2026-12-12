<?php

namespace Rosetta\Testing;

use PHPUnit\Framework\Assert as PHPUnit;

/**
 * How a job ran: in PHP (PhpWorker) or in a Laravel Go or Rust worker
 * (ForeignWorker).
 *
 * The assertions fail closed. A job succeeded only if its last attempt
 * succeeded, the worker exited cleanly, and nothing was left on its queue;
 * anything else (a retry still waiting, an outcome the worker didn't report,
 * a crashed worker) fails both assertSucceeded() and assertFailed(), with
 * the worker's output.
 */
final class JobRun
{
    /**
     * @param  string  $runner  "php", or the foreign app's label, such as "go"
     * @param  list<array{outcome: string, error: ?string}>  $attempts  in order, as the worker reported them
     * @param  int  $remaining  jobs left on the run's queue: waiting, delayed or reserved
     */
    public function __construct(
        public readonly string $runner,
        public readonly string $job,
        public readonly ?string $id,
        public readonly array $attempts,
        public readonly int $exitCode = 0,
        public readonly string $output = '',
        public readonly int $remaining = 0,
    ) {}

    /**
     * The last attempt's outcome: "succeeded", "failed", "retrying",
     * "released", "deleted", "debounced" or "missing models"; "unfinished"
     * when jobs were left on the queue; "worker error" when the worker exited
     * with an error; null when the worker reported no attempt.
     */
    public function outcome(): ?string
    {
        return match (true) {
            $this->exitCode !== 0 => 'worker error',
            $this->remaining > 0 => 'unfinished',
            default => $this->last()['outcome'] ?? null,
        };
    }

    public function succeeded(): bool
    {
        return $this->outcome() === 'succeeded';
    }

    public function failed(): bool
    {
        return $this->outcome() === 'failed';
    }

    /**
     * The last attempt's error message, if it had one.
     */
    public function error(): ?string
    {
        return $this->last()['error'] ?? null;
    }

    /**
     * @return array{outcome: string, error: ?string}|null
     */
    private function last(): ?array
    {
        return $this->attempts === [] ? null : $this->attempts[array_key_last($this->attempts)];
    }

    public function assertSucceeded(): self
    {
        PHPUnit::assertSame('succeeded', $this->outcome(), $this->explain('succeed'));

        return $this;
    }

    /**
     * Assert the job failed for good, optionally with an error containing
     * $message.
     */
    public function assertFailed(?string $message = null): self
    {
        PHPUnit::assertSame('failed', $this->outcome(), $this->explain('fail'));

        if ($message !== null) {
            PHPUnit::assertStringContainsString($message, (string) $this->error(), "The [{$this->job}] job failed in {$this->runner} with a different error.");
        }

        return $this;
    }

    private function explain(string $expected): string
    {
        $outcome = $this->outcome() ?? 'no outcome reported';
        $detail = match ($this->outcome()) {
            'worker error' => "The worker exited with code {$this->exitCode}.",
            'unfinished' => "{$this->remaining} job(s) were left on the queue: a retry waiting for its backoff, a delayed job, or a job the worker never took.",
            null => "The worker didn't report the job. Is it registered in the app (jobs.All in Go, the jobs module in Rust), under the name [{$this->job}]?",
            default => $this->error() !== null ? "Its error: {$this->error()}" : '',
        };

        return trim("Expected the [{$this->job}] job to {$expected} in {$this->runner}, but its outcome was: {$outcome}. {$detail}")
            .($this->output !== '' ? "\n\nWorker output:\n{$this->output}" : '');
    }
}
