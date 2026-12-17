<?php

namespace Rosetta\Tests;

use Illuminate\Queue\Attributes\Queue;
use Rosetta\Concerns\Portable;
use Rosetta\Contracts\PortableJob;
use Rosetta\Facades\Rosetta;
use Rosetta\JobDefinition;
use Rosetta\Porting\JobSource;
use Rosetta\Tests\Fixtures\Data\Channel;

class JobDefinitionTest extends TestCase
{
    public function test_native_queue_defaults_are_shared_by_dispatch_registration_and_porting(): void
    {
        $expected = class_exists(Queue::class) ? 'rust' : 'go';
        $this->assertSame($expected, JobSource::read(AttributedJob::class, __DIR__)->queue);
        $this->registry()->handleHere(AttributedJob::class);
        $this->assertSame($expected, $this->registry()->get(AttributedJob::jobName())->queue);

        Rosetta::fake();
        AttributedJob::dispatch(42);
        AttributedJob::dispatch(43)->onQueue('php');
        Rosetta::assertDispatchedOn($expected, AttributedJob::class, fn ($job) => $job->id === 42);
        Rosetta::assertDispatchedOn('php', AttributedJob::class, fn ($job) => $job->id === 43);
        Rosetta::assertDispatchedWithPayload(AttributedJob::class, ['id' => 42]);
    }

    public function test_legacy_queue_wins_and_a_child_can_override_inherited_defaults(): void
    {
        $this->assertSame('legacy', JobDefinition::fromClass(QueueConstantJob::class)->queue);
        $this->assertSame('media', JobDefinition::fromClass(ChildQueueJob::class)->queue);
        $this->assertNull(JobDefinition::fromClass(EmptyQueueJob::class)->queue);
    }

    public function test_enum_queue_defaults_resolve_to_strings(): void
    {
        $this->assertSame('7', JobDefinition::fromClass(NumberedQueueJob::class)->queue);
        $this->assertSame(class_exists(Queue::class) ? 'email' : null, JobDefinition::fromClass(EmailJob::class)->queue);
    }

    public function test_a_constructor_field_named_queue_is_payload_data(): void
    {
        Rosetta::fake();
        QueueDataJob::dispatch('inbox');
        Rosetta::assertDispatchedOn('php', QueueDataJob::class);
        Rosetta::assertDispatchedWithPayload(QueueDataJob::class, ['queue' => 'inbox']);
    }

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

        $this->assertNull($definition->queue);
        $this->assertNull($definition->tries);
        $this->assertNull($definition->timeout);
        $this->assertNull($definition->maxErrors);
        $this->assertSame([], $definition->backoff);
        $this->assertSame([], JobSource::read(HiddenDefaults::class, __DIR__)->policy);
    }

    public function test_unsupported_defaults_are_ignored(): void
    {
        $definition = JobDefinition::fromClass(UnsupportedDefaults::class);

        $this->assertNull($definition->queue);
        $this->assertNull($definition->tries);
        $this->assertSame([], $definition->backoff);
        $this->assertSame([], JobSource::read(UnsupportedDefaults::class, __DIR__)->policy);
    }
}

#[Queue('rust')]
class AttributedJob implements PortableJob
{
    use Portable;

    public string $queue = 'go';

    public function __construct(public int $id) {}
}

class QueueConstantJob extends AttributedJob
{
    public const QUEUE = 'legacy';
}

class ChildQueueJob extends AttributedJob
{
    public string $queue = 'media';
}

class EmptyQueueJob extends AttributedJob
{
    public string $queue = '';
}

enum NumberedQueue: int
{
    case Imports = 7;
}

class NumberedQueueJob implements PortableJob
{
    use Portable;

    public NumberedQueue $queue = NumberedQueue::Imports;
}

#[Queue(Channel::Email)]
trait EmailQueue {}

class EmailJob implements PortableJob
{
    use EmailQueue, Portable;
}

class QueueDataJob implements PortableJob
{
    use Portable;

    public string $queue = 'outbox';

    public function __construct(string $queue)
    {
        $this->queue = $queue;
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

    protected string $queue = 'hidden';

    public static int $tries = 9;

    protected int $timeout = 90;

    private array $backoff = [5];

    private int $maxExceptions = 4;
}

class UnsupportedDefaults implements PortableJob
{
    use Portable;

    public static string $queue = 'static';

    public string $tries = '3';

    public array $backoff = [1, '2'];
}
