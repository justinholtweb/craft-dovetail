<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Services;

use InvalidArgumentException;
use JustinHoltWeb\Dovetail\Events\RegisterGenerators;
use JustinHoltWeb\Dovetail\Generators\GeneratorInterface;
use JustinHoltWeb\Dovetail\Generators\GoGenerator;
use JustinHoltWeb\Dovetail\Generators\RustGenerator;
use JustinHoltWeb\Dovetail\Plugin;

/**
 * The languages Dovetail generates code for. Rust comes first: it's the recommended target.
 */
class Generators
{
    /** @var array<string, class-string<GeneratorInterface>>|null */
    private ?array $types = null;

    /**
     * @return array<string, class-string<GeneratorInterface>> handle => class
     */
    public function all(): array
    {
        if ($this->types === null) {
            $event = new RegisterGenerators([RustGenerator::class, GoGenerator::class]);
            event($event);

            $this->types = [];
            foreach ($event->generators as $class) {
                if (is_subclass_of($class, GeneratorInterface::class)) {
                    $this->types[$class::handle()] = $class;
                }
            }
        }

        return $this->types;
    }

    public function get(string $handle): GeneratorInterface
    {
        $class = $this->all()[$handle] ?? null;
        if ($class === null) {
            throw new InvalidArgumentException("No generator called “{$handle}”. Try: ".implode(', ', array_keys($this->all())).'.');
        }

        if ($class === GoGenerator::class) {
            return new GoGenerator((string) (Plugin::settings()->goPackage ?: 'dovetail'));
        }

        return new $class;
    }
}
