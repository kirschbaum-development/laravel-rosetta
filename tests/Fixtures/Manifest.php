<?php

namespace Rosetta\Tests\Fixtures;

use Rosetta\Tests\Fixtures\Handlers\ProcessThingHandler;
use Rosetta\Tests\Fixtures\Jobs\ProcessThing;

/**
 * Shaped like a generated manifest.
 */
final class Manifest
{
    public const APP = 'php';

    public const HANDLERS = [
        ProcessThing::class => ProcessThingHandler::class,
    ];
}
