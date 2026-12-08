<?php

namespace Rosetta\Tests\Fixtures\Jobs;

use DateTimeInterface;
use Rosetta\Concerns\Dispatchable;
use Rosetta\Contracts\PortableJob;
use Rosetta\Support\Field;

/**
 * A hand-written portable job, shaped like the generated ones.
 */
final class ProcessThing implements PortableJob
{
    use Dispatchable;

    public const NAME = 'things.process';

    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public readonly int $thingId,
        public readonly array $tags,
        public readonly ?DateTimeInterface $at = null,
    ) {}

    public static function jobName(): string
    {
        return self::NAME;
    }

    public function toPayload(): array
    {
        return [
            'thing_id' => $this->thingId,
            'tags' => array_values($this->tags),
            'at' => Field::formatDateTime($this->at),
        ];
    }

    public static function fromPayload(array $data): static
    {
        return new self(
            thingId: Field::required($data, 'thing_id', Field::int(...)),
            tags: Field::required($data, 'tags', fn (mixed $value, string $path) => Field::list($value, $path, Field::string(...))),
            at: Field::optional($data, 'at', Field::dateTime(...)),
        );
    }
}
