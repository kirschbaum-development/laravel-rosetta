<?php

namespace Rosetta\Tests;

use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Rosetta\JobDefinition;
use Rosetta\Porting\JobSource;

class JobDefinitionTest extends TestCase
{
    public function test_scalar_backoff_and_exception_limit_are_shared_with_porting(): void
    {
        $definition = JobDefinition::fromClass(RetryDefaults::class);

        $this->assertSame([0], $definition->backoff);
        $this->assertSame(2, $definition->maxErrors);
        $this->assertSame([
            'tries' => 3, 'timeout' => 60, 'maxExceptions' => 2, 'backoff' => [0],
        ], JobSource::read(RetryDefaults::class, __DIR__)->policy);
    }

    public function test_generated_constants_override_property_defaults_in_both_paths(): void
    {
        $definition = JobDefinition::fromClass(RetryConstants::class);

        $this->assertSame(0, $definition->tries);
        $this->assertSame(120, $definition->timeout);
        $this->assertSame([5, 10], $definition->backoff);
        $this->assertSame(4, $definition->maxErrors);
        $this->assertSame(600, $definition->retryFor);
        $this->assertSame([
            'tries' => 0, 'timeout' => 120, 'maxExceptions' => 4, 'backoff' => [5, 10], 'retryFor' => 600,
        ], JobSource::read(RetryConstants::class, __DIR__)->policy);
    }

    public function test_only_public_instance_defaults_are_policy(): void
    {
        $definition = JobDefinition::fromClass(HiddenDefaults::class);

        $this->assertNull($definition->tries);
        $this->assertNull($definition->timeout);
        $this->assertNull($definition->maxErrors);
        $this->assertSame([], $definition->backoff);
        $this->assertSame([], JobSource::read(HiddenDefaults::class, __DIR__)->policy);
    }

    public function test_unsupported_defaults_are_ignored(): void
    {
        $definition = JobDefinition::fromClass(UnsupportedDefaults::class);

        $this->assertNull($definition->tries);
        $this->assertSame([], $definition->backoff);
        $this->assertSame([], JobSource::read(UnsupportedDefaults::class, __DIR__)->policy);
    }
}

class RetryDefaults implements PortableJob
{
    use Portable;

    public int $tries = 3;

    public int $timeout = 60;

    public int $backoff = 0;

    public int $maxExceptions = 2;
}

class RetryConstants extends RetryDefaults
{
    public const TRIES = 0;

    public const TIMEOUT = 120;

    public const BACKOFF = [5, 10];

    public const MAX_ERRORS = 4;

    public const RETRY_FOR = 600;
}

class HiddenDefaults implements PortableJob
{
    use Portable;

    public static int $tries = 9;

    protected int $timeout = 90;

    private array $backoff = [5];

    private int $maxExceptions = 4;
}

class UnsupportedDefaults implements PortableJob
{
    use Portable;

    public string $tries = '3';

    public array $backoff = [1, '2'];
}
