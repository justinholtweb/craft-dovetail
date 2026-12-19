<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Events;

use JustinHoltWeb\Dovetail\Generators\GeneratorInterface;

/**
 * Lets a plugin add a language to Dovetail's code generators.
 */
class RegisterGenerators
{
    /**
     * @param  list<class-string<GeneratorInterface>>  $generators
     */
    public function __construct(
        public array $generators = [],
    ) {}
}
