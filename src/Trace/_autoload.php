<?php

declare(strict_types=1);

use Beacon\PHP\Trace\DatabaseAliases;
use Beacon\PHP\Trace\DatabaseAliasProcessor;

if (getenv('COMPOSER_DEV_MODE') === false && !defined('BEACON_STANDALONE_LOADED')
    && ($mapping = getenv('BEACON_SERVICE_MAPPING')) !== false) {
    DatabaseAliasProcessor::register(DatabaseAliases::parse($mapping));
    unset($mapping);
}
