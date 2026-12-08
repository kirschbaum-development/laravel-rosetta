<?php

namespace Rosetta\Codegen\Exceptions;

use RuntimeException;

/**
 * A contract or rosetta.json is invalid or uses something the generator
 * doesn't support.
 */
class ContractException extends RuntimeException {}
