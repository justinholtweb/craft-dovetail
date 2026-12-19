<?php

namespace justinholtweb\dovetail\events;

use yii\base\Event;

/**
 * Lets a plugin tell Dovetail which kind its field type publishes as.
 *
 * ```php
 * Event::on(ContractBuilder::class, ContractBuilder::EVENT_REGISTER_FIELD_KINDS, function(RegisterFieldKindsEvent $event) {
 *     $event->kinds[MyRatingField::class] = Kind::INTEGER;
 * });
 * ```
 *
 * The value is then read the same way a built-in field of that kind is.
 */
class RegisterFieldKindsEvent extends Event
{
    /** @var array<class-string, string> Field class => one of the Kind constants. */
    public array $kinds = [];
}
