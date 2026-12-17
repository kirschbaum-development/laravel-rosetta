<?php

namespace Rosetta\Jobs;

use Illuminate\Container\Container;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Str;
use Rosetta\Contracts\PortableJob;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\Exceptions\NotHandledHereException;
use Rosetta\Exceptions\UnknownJobException;
use Rosetta\JobDefinition;
use Rosetta\Payload;
use Rosetta\Registry;
use Throwable;

/**
 * A portable job reserved by a PHP worker.
 *
 * It plugs the v1 payload into Laravel's worker: `php artisan queue:work`
 * handles timeouts, retries, backoff, events, and failed job logging as usual,
 * while the retry policy comes from the job's contract (the consumer owns it),
 * and the job runs through its handler class instead of unserialize().
 */
abstract class RosettaJob extends Job implements JobContract
{
    protected ?Payload $decoded = null;

    protected ?InvalidPayloadException $unreadable = null;

    protected ?string $laravelBody = null;

    protected PortableJob|array|null $typed = null;

    public function __construct(
        Container $container,
        protected Registry $registry,
        protected string $raw,
        protected int $reservedAttempts,
        ?string $connectionName,
        ?string $queue,
    ) {
        $this->container = $container;
        $this->connectionName = $connectionName;
        $this->queue = $queue;

        try {
            $this->decoded = Payload::decode($raw);
        } catch (InvalidPayloadException $e) {
            $this->unreadable = $e;
        }
    }

    /**
     * Run the job through its handler.
     */
    public function fire()
    {
        if ($this->unreadable) {
            $this->fail($this->unreadable);

            return;
        }

        $definition = $this->registry->find($this->decoded->job);

        if ($definition === null) {
            $this->fail(UnknownJobException::named($this->decoded->job));

            return;
        }

        if (! $definition->handledHere || $definition->handler === null) {
            $this->fail(NotHandledHereException::for($definition->name, $definition->consumer ?? 'another'));

            return;
        }

        try {
            $this->typed = $this->hydrate($definition);
        } catch (InvalidPayloadException $e) {
            $this->fail($e);

            return;
        }

        $this->instance = $this->handler($definition);

        $this->container->call([$this->instance, 'handle'], $this->parameters($definition));

        // Like CallQueuedHandler, a job that ran without releasing or
        // failing itself is done.
        if (! $this->isDeletedOrReleased()) {
            $this->delete();
        }
    }

    /**
     * Call the handler's failed() method, when it has one.
     *
     * @param  Throwable|null  $e
     */
    protected function failed($e)
    {
        $definition = $this->decoded ? $this->registry->find($this->decoded->job) : null;

        if ($definition?->handler === null || ! method_exists($definition->handler, 'failed')) {
            return;
        }

        try {
            $this->typed ??= $this->hydrate($definition);
        } catch (InvalidPayloadException) {
            return;
        }

        $this->instance ??= $this->handler($definition);

        $this->container->call([$this->instance, 'failed'], [
            ...$this->parameters($definition),
            'exception' => $e,
            'e' => $e,
            Throwable::class => $e,
        ]);
    }

    /**
     * The object whose handle() runs the job: the job itself when its class
     * handles itself (Rosetta::handleHere()), or a separate handler class.
     */
    protected function handler(JobDefinition $definition): object
    {
        if ($definition->handler === $definition->class && $this->typed instanceof PortableJob) {
            return $this->typed;
        }

        return $this->container->make($definition->handler);
    }

    protected function hydrate(JobDefinition $definition): PortableJob|array
    {
        // Only the native worker can settle the producer's cache lock.
        if (isset($this->decoded->extra['unique'])) {
            throw new InvalidPayloadException('Rosetta cannot release a native unique job lock. Use the originating framework’s worker and check the lock before redispatching.');
        }

        $data = $this->decoded->dataArray();

        return $definition->class !== null ? $definition->class::fromPayload($data) : $data;
    }

    /**
     * The parameters a handler's handle() and failed() methods may ask for:
     * the typed job (by class or as $job), the raw data, and this queue job.
     *
     * @return array<string, mixed>
     */
    protected function parameters(JobDefinition $definition): array
    {
        $parameters = [
            'job' => $this->typed,
            'data' => $this->decoded->dataArray(),
            'payload' => $this->decoded,
            RosettaJob::class => $this,
            static::class => $this,
            JobContract::class => $this,
            Payload::class => $this->decoded,
        ];

        if ($this->typed instanceof PortableJob) {
            $parameters[$this->typed::class] = $this->typed;
        }

        return $parameters;
    }

    public function getRawBody()
    {
        // Laravel's tooling (failed job providers, Horizon, events) expects a
        // `uuid` and a `displayName`, so expose them alongside the v1 keys.
        return $this->laravelBody ??= $this->decoded?->encodeForLaravel() ?? json_encode([
            // An unreadable payload still needs an identity to be logged as
            // a failed job; the original bytes are kept for inspection.
            'uuid' => (string) Str::uuid7(),
            'displayName' => 'unreadable',
            'job' => 'unreadable',
            'unreadable_payload' => $this->raw,
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * The payload exactly as it was stored.
     */
    public function getStoredBody(): string
    {
        return $this->raw;
    }

    public function portablePayload(): ?Payload
    {
        return $this->decoded;
    }

    public function uuid()
    {
        return $this->decoded?->id;
    }

    public function attempts()
    {
        return $this->reservedAttempts;
    }

    public function getName()
    {
        return $this->decoded?->job ?? 'unreadable';
    }

    public function resolveName()
    {
        return $this->getName();
    }

    public function resolveQueuedJobClass()
    {
        return $this->definition()?->class ?? $this->getName();
    }

    public function maxTries()
    {
        return $this->definition()?->tries;
    }

    public function maxExceptions()
    {
        return $this->definition()?->maxErrors;
    }

    public function backoff()
    {
        $backoff = $this->definition()?->backoff ?? [];

        return $backoff === [] ? null : implode(',', $backoff);
    }

    public function timeout()
    {
        return $this->definition()?->timeout;
    }

    public function retryUntil()
    {
        $retryFor = $this->definition()?->retryFor;

        return $retryFor && $this->decoded ? $this->decoded->dispatchedAt + $retryFor : null;
    }

    public function shouldFailOnTimeout()
    {
        return false;
    }

    protected function definition(): ?JobDefinition
    {
        return $this->decoded ? $this->registry->find($this->decoded->job) : null;
    }
}
