<?php

/**
 * Bootstrap for the unit tests.
 *
 * They don't boot Craft: the contract, the differ and the generators are pure PHP and shared with
 * the Craft 6 line, and keeping them testable without a database keeps them that way.
 */

require __DIR__ . '/../vendor/autoload.php';
