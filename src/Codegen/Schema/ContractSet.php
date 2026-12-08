<?php

namespace Rosetta\Codegen\Schema;

/**
 * Every job contract and named type in the monorepo.
 */
final class ContractSet
{
    /**
     * @param  array<string, JobSpec>  $jobs  by job name
     * @param  array<string, ObjectSpec>  $objects  by type name
     * @param  array<string, EnumSpec>  $enums  by type name
     */
    public function __construct(
        public readonly array $jobs,
        public readonly array $objects,
        public readonly array $enums,
    ) {}

    /**
     * @return list<JobSpec>
     */
    public function consumedBy(string $app): array
    {
        return array_values(array_filter($this->jobs, fn (JobSpec $job) => $job->consumedBy($app)));
    }
}
