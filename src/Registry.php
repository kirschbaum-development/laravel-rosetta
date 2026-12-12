<?php

namespace Rosetta;

use Rosetta\Contracts\PortableJob;
use Rosetta\Exceptions\UnknownJobException;

/**
 * Maps stable job names to their definitions.
 *
 * Definitions come from the generated manifest (see `rosetta:generate`), and may
 * be extended at runtime with `Rosetta::handle('name', Handler::class)` for jobs
 * that have no generated class.
 */
class Registry
{
    /** @var array<string, JobDefinition> */
    protected array $byName = [];

    /** @var array<class-string, string> */
    protected array $byClass = [];

    protected ?string $app = null;

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     */
    public function __construct(array $definitions = [])
    {
        foreach ($definitions as $name => $definition) {
            $this->register(JobDefinition::fromArray($name, $definition));
        }
    }

    /**
     * Load the definitions listed by a generated manifest class.
     *
     * @param  class-string|null  $manifest
     */
    public static function fromManifest(?string $manifest): static
    {
        $registry = new static;

        // An app that only dispatches portable jobs has no manifest: each
        // generated job class carries its own name and queue.
        if ($manifest === null || ! class_exists($manifest)) {
            return $registry;
        }

        $registry->app = defined("{$manifest}::APP") ? $manifest::APP : null;

        foreach (defined("{$manifest}::HANDLERS") ? $manifest::HANDLERS : [] as $job => $handler) {
            $registry->register(JobDefinition::fromClass($job, $handler));
        }

        return $registry;
    }

    /**
     * This app's name in rosetta.json, which is also the queue its jobs are
     * routed to.
     */
    public function app(): ?string
    {
        return $this->app;
    }

    public function register(JobDefinition $definition): void
    {
        $this->byName[$definition->name] = $definition;

        if ($definition->class !== null) {
            $this->byClass[$definition->class] = $definition->name;
        }
    }

    /**
     * Handle the named job with the given class in this application.
     *
     * @param  class-string  $handler
     */
    public function handle(string $name, string $handler): void
    {
        $definition = $this->byName[$name] ?? new JobDefinition($name);

        $this->register($definition->withHandler($handler));
    }

    /**
     * Let this app's portable worker run the job with the class's own
     * handle() method, as an ordinary Laravel job would.
     *
     * @param  class-string<PortableJob>  $class
     */
    public function handleHere(string $class): void
    {
        $this->register(JobDefinition::fromClass($class, $class));
    }

    public function find(string $name): ?JobDefinition
    {
        return $this->byName[$name] ?? null;
    }

    /**
     * @throws UnknownJobException
     */
    public function get(string $name): JobDefinition
    {
        return $this->find($name) ?? throw UnknownJobException::named($name);
    }

    public function forJob(PortableJob $job): JobDefinition
    {
        $name = $job::jobName();

        return $this->byName[$name] ?? JobDefinition::fromClass($job::class);
    }

    /**
     * @return array<string, JobDefinition>
     */
    public function all(): array
    {
        return $this->byName;
    }
}
