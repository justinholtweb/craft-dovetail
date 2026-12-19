<?php

declare(strict_types=1);

namespace JustinHoltWeb\Dovetail\Events;

/**
 * Lets a plugin tell Dovetail which kind its field type publishes as.
 *
 * ```php
 * Event::listen(function (RegisterFieldKinds $event) {
 *     $event->kinds[MyRatingField::class] = Kind::INTEGER;
 * });
 * ```
 */
class RegisterFieldKinds
{
    /**
     * @param  array<class-string, string>  $kinds  Field class => one of the Kind constants.
     */
    public function __construct(
        public array $kinds = [],
    ) {}
}
