<?php

namespace Rosetta\Codegen\Generators;

use Rosetta\Codegen\AppTarget;
use Rosetta\Codegen\GeneratedFile;
use Rosetta\Codegen\RosettaConfig;
use Rosetta\Codegen\Schema\ContractSet;

interface Generator
{
    /**
     * @return list<GeneratedFile>
     */
    public function generate(ContractSet $contracts, AppTarget $app, RosettaConfig $config): array;

    /**
     * Directories whose generated files are removed when their contract is.
     *
     * @return list<string>
     */
    public function ownedDirectories(AppTarget $app): array;
}
