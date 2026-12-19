<?php

namespace justinholtweb\dovetail\events;

use yii\base\Event;

/**
 * Lets a plugin add a language to Dovetail's code generators.
 */
class RegisterGeneratorsEvent extends Event
{
    /** @var list<class-string<\justinholtweb\dovetail\generators\GeneratorInterface>> */
    public array $generators = [];
}
