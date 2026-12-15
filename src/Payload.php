<?php

namespace Rosetta;

use Illuminate\Support\Str;
use Rosetta\Exceptions\InvalidPayloadException;
use Rosetta\Support\Field;
use stdClass;

/**
 * A job as the portable (v1) queue protocol stores it.
 *
 * This is the payload format that Laravel Go (go.laravel.com/queue/payload.go)
 * and Laravel Rust (laravel-rust-queue/src/queue/payload.rs) both write:
 *
 *   {"version":1,"id":"<uuidv7>","job":"<name>","data":{...},"dispatched_at":<unix seconds>}
 *
 * Retry policy (tries, backoff, timeout) is intentionally NOT part of the
 * payload: the consuming application owns it. Attempts are tracked by the
 * backend (Redis hash, database column), never inside the payload.
 */
final class Payload
{
    public const VERSION = 1;

    /**
     * Keys this package knows how to carry. Anything else found on a decoded
     * payload (written by a newer framework version, for example) is kept
     * verbatim in $extra so that a re-push never drops it.
     */
    private const KNOWN = ['version', 'id', 'job', 'data', 'dispatched_at'];

    /**
     * @param  array<string, mixed>|stdClass  $data
     * @param  array<string, mixed>  $extra
     */
    public function __construct(
        public readonly string $id,
        public readonly string $job,
        public readonly array|stdClass $data,
        public readonly int $dispatchedAt,
        public readonly array $extra = [],
    ) {}

    /**
     * Create a payload for a new dispatch.
     *
     * @param  array<string, mixed>|stdClass  $data
     */
    public static function make(string $job, array|stdClass $data, ?int $dispatchedAt = null): self
    {
        return new self(
            id: (string) Str::uuid7(),
            job: $job,
            data: $data,
            dispatchedAt: $dispatchedAt ?? now()->getTimestamp(),
        );
    }

    /**
     * Decode a raw payload string.
     *
     * @throws InvalidPayloadException
     */
    public static function decode(string $raw): self
    {
        // Decode as objects first so empty JSON objects ({}) survive a
        // round trip instead of turning into PHP's ambiguous [].
        try {
            $object = json_decode($raw, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new InvalidPayloadException('The queued job is not valid JSON: '.$e->getMessage(), previous: $e);
        }

        if (! $object instanceof stdClass) {
            throw new InvalidPayloadException('The queued job is not a JSON object.');
        }

        self::validateNumbers($object);

        $version = $object->version ?? null;

        if ($version !== self::VERSION) {
            throw new InvalidPayloadException(sprintf(
                'The queued job was written in payload format %s, which this application can\'t read (expected %d).',
                json_encode($version), self::VERSION,
            ));
        }

        foreach (['id', 'job'] as $key) {
            if (! isset($object->{$key}) || ! is_string($object->{$key}) || $object->{$key} === '') {
                throw new InvalidPayloadException("The queued job has no \"{$key}\".");
            }
        }

        $extra = [];

        foreach (get_object_vars($object) as $key => $value) {
            if (! in_array($key, self::KNOWN, true)) {
                $extra[$key] = $value;
            }
        }

        // Laravel Rust's Queueable derive serializes a unit struct as null.
        $data = $object->data ?? new stdClass;

        // queue:retry re-encodes an empty object as [].
        if (! $data instanceof stdClass && $data !== []) {
            throw new InvalidPayloadException('The queued job data must be a JSON object.');
        }

        return new self(
            id: $object->id,
            job: $object->job,
            data: self::objectify($data),
            dispatchedAt: property_exists($object, 'dispatched_at') ? Field::int($object->dispatched_at, 'dispatched_at') : 0,
            extra: $extra,
        );
    }

    // json_decode accepts exponents such as 1e999 as INF. Reject them before
    // Laravel tries to re-encode the envelope, including any extra metadata.
    private static function validateNumbers(array|stdClass $values): void
    {
        foreach ($values as $value) {
            if (is_array($value) || $value instanceof stdClass) {
                self::validateNumbers($value);
            } elseif (is_float($value) && ! is_finite($value)) {
                throw new InvalidPayloadException('The queued job contains a non-finite number.');
            }
        }
    }

    /**
     * The job's data as an associative array, for hydrating a typed job.
     *
     * @return array<string, mixed>
     */
    public function dataArray(): array
    {
        $decoded = json_decode(json_encode($this->data, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Encode the payload in the v1 wire format.
     */
    public function encode(): string
    {
        $payload = [
            'version' => self::VERSION,
            'id' => $this->id,
            'job' => $this->job,
            'data' => self::objectify($this->data),
            'dispatched_at' => $this->dispatchedAt,
        ] + $this->extra;

        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Encode the payload with the keys Laravel PHP's own queue tooling reads
     * (uuid, displayName), for the failed job provider, events, and Horizon.
     */
    public function encodeForLaravel(): string
    {
        $payload = json_decode($this->encode(), false, 512, JSON_THROW_ON_ERROR);
        $payload->uuid = $this->id;
        $payload->displayName = $this->job;

        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * Normalize a raw payload that went through PHP tooling (queue:retry
     * decodes and re-encodes payloads as arrays) back into canonical v1 JSON.
     */
    public static function normalize(string $raw): string
    {
        $payload = self::decode($raw);
        $extra = $payload->extra;

        unset($extra['uuid'], $extra['displayName'], $extra['attempts']);

        foreach (['context', 'hidden_context'] as $key) {
            if (($extra[$key] ?? null) === []) {
                unset($extra[$key]);
            }
        }

        return (new self($payload->id, $payload->job, $payload->data, $payload->dispatchedAt, $extra))->encode();
    }

    /**
     * A copy of this payload with a new dispatch time (used when retrying).
     */
    public function withDispatchedAt(int $timestamp): self
    {
        return new self($this->id, $this->job, $this->data, $timestamp, $this->extra);
    }

    /**
     * The data must always be a JSON object, never a list.
     */
    private static function objectify(array|stdClass $data): array|stdClass
    {
        if ($data instanceof stdClass) {
            return $data;
        }

        if ($data === []) {
            return new stdClass;
        }

        if (array_is_list($data)) {
            throw new InvalidPayloadException('A portable job\'s data must be a JSON object, not a list.');
        }

        return $data;
    }
}
