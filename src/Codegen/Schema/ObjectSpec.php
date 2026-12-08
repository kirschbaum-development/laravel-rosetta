<?php

namespace Rosetta\Codegen\Schema;

/**
 * A named object type: a job's data, or a nested object within it.
 */
final class ObjectSpec
{
    /**
     * @param  list<FieldSpec>  $fields
     */
    public function __construct(
        public readonly string $name,
        public readonly array $fields,
        public readonly ?string $description = null,
    ) {}

    public function uses(string $kind): bool
    {
        foreach ($this->fields as $field) {
            if ($field->type->uses($kind)) {
                return true;
            }
        }

        return false;
    }

    public function hasOptionalFields(): bool
    {
        foreach ($this->fields as $field) {
            if (! $field->required) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function requiredNames(): array
    {
        return array_values(array_map(
            fn (FieldSpec $field) => $field->name,
            array_filter($this->fields, fn (FieldSpec $field) => $field->required),
        ));
    }
}
