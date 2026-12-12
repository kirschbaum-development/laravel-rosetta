<?php

namespace Rosetta\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Foundation\Application;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use RuntimeException;
use Throwable;

/**
 * A portable job that keeps its PHP handle(), as a job being moved to Go or
 * Rust does: the reference for parity tests, and a fallback with
 * Rosetta::handleHere().
 */
final class TallyWords implements PortableJob
{
    use Portable;

    public const QUEUE = 'words';

    /** @var list<array{text: string, total: float, injected: bool}> */
    public static array $handled = [];

    /** @var list<string> */
    public static array $failed = [];

    public function __construct(
        public readonly string $text,
        public readonly float $weight = 1.0,
    ) {}

    public function handle(Application $app): void
    {
        if ($this->text === '') {
            throw new RuntimeException('There is nothing to count.');
        }

        self::$handled[] = ['text' => $this->text, 'total' => str_word_count($this->text) * $this->weight, 'injected' => $app->bound('config')];
    }

    public function failed(Throwable $exception): void
    {
        self::$failed[] = $exception->getMessage();
    }

    public static function reset(): void
    {
        self::$handled = [];
        self::$failed = [];
    }
}
