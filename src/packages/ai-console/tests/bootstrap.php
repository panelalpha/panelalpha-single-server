<?php

/*
 * The AI Console suite's PHPUnit bootstrap (phpunit.xml here). It runs on the
 * install that requires panelalpha/ai-console – src/backend's `vendor`, or
 * the one `COMPOSER_VENDOR_DIR` names (bootstrap/vendor.php) – and maps the
 * suite's own namespace, `Tests\AiConsole\`, which no edition's Composer file
 * has to name. The host's test helpers (`Tests\`) come from that install.
 */

$vendorDirectory = require __DIR__.'/../../../backend/bootstrap/vendor.php';

if (! is_file($vendorDirectory.'/autoload.php')) {
    fwrite(STDERR, "The AI Console suite needs the panel's install in {$vendorDirectory}: run `composer install` in src/backend.\n");
    exit(1);
}

/** @var Composer\Autoload\ClassLoader $loader */
$loader = require $vendorDirectory.'/autoload.php';

if (! class_exists(\PanelAlpha\AiConsole\AiConsoleServiceProvider::class)) {
    fwrite(STDERR, "{$vendorDirectory} does not have panelalpha/ai-console: the edition installed there leaves the AI Console out.\n");
    exit(1);
}

$loader->addPsr4('Tests\\AiConsole\\', __DIR__.'/');

// The suite tests the console where the release offers it; ConsoleAvailabilityTest turns it off.
putenv('AI_CONSOLE_AVAILABLE=true');
$_ENV['AI_CONSOLE_AVAILABLE'] = $_SERVER['AI_CONSOLE_AVAILABLE'] = 'true';

unset($vendorDirectory, $loader);
