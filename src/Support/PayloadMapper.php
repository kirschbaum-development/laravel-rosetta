<?php

namespace Rosetta\Support;

use BackedEnum;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Str;
use JsonSerializable;
use LogicException;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Rosetta\Contracts\PortableData;
use Rosetta\Exceptions\InvalidPayloadException;
use UnitEnum;

/**
 * Maps a class to its wire shape through its constructor, for the Portable
 * trait: each parameter becomes a snake_case key, read from the property of
 * the same name and cast back by the parameter's type.
 *
 * Supported types: int, float, string, bool, array (passed through as JSON),
 * mixed, backed enums, DateTimeInterface classes, PortableData classes, and
 * nullable versions of each.
 */
final class PayloadMapper
{
    /** @var array<class-string, list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>> */
    private static array $fields = [];

    /**
     * @return array<string, mixed>
     */
    public static function toPayload(object $object): array
    {
        $payload = [];

        foreach (self::fields($object::class) as $field) {
            $property = new ReflectionProperty($object, $field['name']);

            $payload[$field['key']] = self::write($property->getValue($object), $object::class.'::$'.$field['name']);
        }

        return $payload;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  array<string, mixed>  $data
     * @return T
     *
     * @throws InvalidPayloadException
     */
    public static function fromPayload(string $class, array $data): object
    {
        $arguments = [];

        foreach (self::fields($class) as $field) {
            $value = $data[$field['key']] ?? null;

            if ($value === null) {
                if (array_key_exists($field['key'], $data) && $field['nullable']) {
                    $arguments[$field['name']] = null;
                } elseif ($field['optional']) {
                    $arguments[$field['name']] = $field['default'];
                } elseif ($field['nullable']) {
                    $arguments[$field['name']] = null;
                } else {
                    throw InvalidPayloadException::missing($field['key']);
                }

                continue;
            }

            $arguments[$field['name']] = self::read($value, $field['key'], $field['type']);
        }

        return new $class(...$arguments);
    }

    private static function read(mixed $value, string $path, ?string $type): mixed
    {
        return match (true) {
            $type === null => $value,
            $type === 'int' => Field::int($value, $path),
            $type === 'float' => Field::float($value, $path),
            $type === 'string' => Field::string($value, $path),
            $type === 'bool' => Field::bool($value, $path),
            $type === 'array' => is_array($value) ? $value : throw InvalidPayloadException::field($path, 'an array or object', $value),
            is_subclass_of($type, BackedEnum::class) => Field::enum($value, $path, $type),
            is_subclass_of($type, PortableData::class) => Field::object($value, $path, $type),
            default => self::dateTime($value, $path, $type),
        };
    }

    /**
     * @param  class-string<DateTimeInterface>  $type
     */
    private static function dateTime(mixed $value, string $path, string $type): DateTimeInterface
    {
        $date = Field::dateTime($value, $path);

        if ($date instanceof $type) {
            return $date;
        }

        /** @var class-string<DateTime> $type */
        return $type::createFromInterface($date);
    }

    private static function write(mixed $value, string $where): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof BackedEnum => $value->value,
            $value instanceof DateTimeInterface => Field::formatDateTime($value),
            $value instanceof PortableData => $value->toPayload(),
            $value instanceof JsonSerializable => self::write($value->jsonSerialize(), $where),
            is_array($value) => array_map(fn ($item) => self::write($item, $where), $value),
            $value instanceof UnitEnum => throw new LogicException("{$where} holds a non-backed enum; give it string or int values so it can cross languages."),
            default => throw new LogicException("{$where} holds a ".get_debug_type($value).', which has no JSON shape. Use a scalar, array, backed enum, date, or PortableData.'),
        };
    }

    /**
     * The class's wire fields: one per constructor parameter, with its JSON key
     * and its type (int, float, string, bool, array, a class name, or null for
     * mixed). rosetta:port uses it to write the Go or Rust side.
     *
     * @param  class-string  $class
     * @return list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>
     */
    public static function describe(string $class): array
    {
        return self::fields($class);
    }

    /**
     * @param  class-string  $class
     * @return list<array{name: string, key: string, type: ?string, nullable: bool, optional: bool, default: mixed}>
     */
    private static function fields(string $class): array
    {
        if (isset(self::$fields[$class])) {
            return self::$fields[$class];
        }

        $reflection = new ReflectionClass($class);
        $fields = [];

        foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
            $where = "{$class}::__construct(\${$parameter->getName()})";

            if ($parameter->isVariadic()) {
                throw new LogicException("{$where} is variadic; portable jobs need named parameters.");
            }

            if (! $reflection->hasProperty($parameter->getName())) {
                throw new LogicException("{$where} has no property of the same name to read it back from. Promote it (public int \${$parameter->getName()}) or add the property.");
            }

            $fields[] = [
                'name' => $parameter->getName(),
                'key' => Str::snake($parameter->getName()),
                'type' => self::type($parameter, $where),
                'nullable' => $parameter->allowsNull(),
                'optional' => $parameter->isDefaultValueAvailable(),
                'default' => $parameter->isDefaultValueAvailable() ? $parameter->getDefaultValue() : null,
            ];
        }

        return self::$fields[$class] = $fields;
    }

    private static function type(ReflectionParameter $parameter, string $where): ?string
    {
        $type = $parameter->getType();

        if ($type === null) {
            return null;
        }

        if (! $type instanceof ReflectionNamedType) {
            throw new LogicException("{$where} has a union or intersection type, which can't be read back from JSON. Use one type.");
        }

        $name = $type->getName();

        if ($name === 'mixed' || in_array($name, ['int', 'float', 'string', 'bool', 'array'], true)) {
            return $name === 'mixed' ? null : $name;
        }

        if (! $type->isBuiltin() && (is_subclass_of($name, BackedEnum::class) || is_a($name, PortableData::class, true) || is_a($name, DateTimeInterface::class, true))) {
            return $name;
        }

        throw new LogicException("{$where} is typed {$name}, which can't cross languages. Use a scalar, array, backed enum, date, or PortableData class.");
    }
}
