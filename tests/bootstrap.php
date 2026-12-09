<?php

declare(strict_types=1);

use Doctrine\Deprecations\Deprecation;

require dirname(__DIR__) . '/vendor/autoload.php';

// Surface Doctrine DBAL deprecations as PHP deprecations, so PHPUnit fails on them.
// Keeps the package on the non-deprecated DBAL 4.x API, ready for DBAL 5.
Deprecation::enableWithTriggerError();
