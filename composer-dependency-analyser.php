<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;
use ShipMonk\ComposerDependencyAnalyser\Config\ErrorType;

$configuration = (new Configuration())
    // Symfony Scheduler parses cron expressions through it.
    ->ignoreErrorsOnPackage('dragonmantank/cron-expression', [ErrorType::UNUSED_DEPENDENCY])
    // Required for its binary, which runs the commands; no class of it is used in src.
    ->ignoreErrorsOnPackage('laminas/laminas-cli', [ErrorType::UNUSED_DEPENDENCY])
    // Only suggested: schedule:work refuses to start without it and its constants are read only then.
    ->ignoreErrorsOnExtension('ext-pcntl', [ErrorType::DEV_DEPENDENCY_IN_PROD]);

// Only the tests of the optional ext-redis client name it, and they skip without the extension. What the analyser reports
// depends on whether it is loaded, and an ignore that matches nothing is an error too.
if (extension_loaded('redis')) {
    $configuration->ignoreErrorsOnExtension('ext-redis', [ErrorType::SHADOW_DEPENDENCY]);
} else {
    $configuration->ignoreUnknownClasses(['Redis']);
}

return $configuration;
