<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$configuration = (new Configuration())
    // Symfony Scheduler parses cron expressions through it.
    ->ignoreErrorsOnPackage('dragonmantank/cron-expression', [ErrorType::UNUSED_DEPENDENCY])
    // Declared up front; each ignore below is removed as its package comes into use.
    ->ignoreErrorsOnPackage('laminas/laminas-cli', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('psr/log', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/cache', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/clock', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/console', [ErrorType::PROD_DEPENDENCY_ONLY_IN_DEV])
    ->ignoreErrorsOnPackage('symfony/lock', [ErrorType::UNUSED_DEPENDENCY])
    ->ignoreErrorsOnPackage('symfony/process', [ErrorType::UNUSED_DEPENDENCY]);

return $configuration;
