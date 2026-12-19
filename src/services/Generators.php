<?php

namespace justinholtweb\dovetail\services;

use InvalidArgumentException;
use justinholtweb\dovetail\events\RegisterGeneratorsEvent;
use justinholtweb\dovetail\generators\GeneratorInterface;
use justinholtweb\dovetail\generators\GoGenerator;
use justinholtweb\dovetail\generators\RustGenerator;
use justinholtweb\dovetail\Plugin;
use yii\base\Component;

/**
 * The languages Dovetail generates code for. Rust comes first: it's the recommended target.
 */
class Generators extends Component
{
    /**
     * @event RegisterGeneratorsEvent Lets a plugin add a language.
     */
    public const EVENT_REGISTER_GENERATORS = 'registerGenerators';

    /** @var array<string, class-string<GeneratorInterface>>|null */
    private ?array $types = null;

    /**
     * @return array<string, class-string<GeneratorInterface>> handle => class
     */
    public function all(): array
    {
        if ($this->types === null) {
            $event = new RegisterGeneratorsEvent([
                'generators' => [RustGenerator::class, GoGenerator::class],
            ]);
            $this->trigger(self::EVENT_REGISTER_GENERATORS, $event);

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
            throw new InvalidArgumentException("No generator called “{$handle}”. Try: " . implode(', ', array_keys($this->all())) . '.');
        }

        if ($class === GoGenerator::class) {
            return new GoGenerator(Plugin::getInstance()->getSettings()->goPackage);
        }

        return new $class();
    }
}
