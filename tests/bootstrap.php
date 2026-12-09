<?php

/**
 * Test bootstrap.
 *
 * Copyright 2026 Titan Virtual Corp.
 * SPDX-License-Identifier: Apache-2.0
 *
 * Prefers Composer's autoloader when `composer install` has been run, and
 * falls back to a PSR-4 loader of its own otherwise.
 *
 * The fallback is not laziness. It means the suite can be run with nothing
 * but PHP and a PHPUnit phar, which is what makes it possible to verify
 * this SDK in an environment where resolving a dependency tree is slow or
 * unavailable -- and an SDK whose tests only run after a successful network
 * fetch is one whose tests do not run when you most need them to.
 */

declare(strict_types=1);

$composer = __DIR__ . '/../vendor/autoload.php';
if (is_file($composer)) {
    require $composer;
    return;
}

spl_autoload_register(static function (string $class): void {
    foreach ([
        'Eventium\\Tests\\' => __DIR__ . '/',
        'Eventium\\' => __DIR__ . '/../src/',
    ] as $prefix => $base) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        $path = $base . str_replace('\\', '/', $relative) . '.php';
        if (is_file($path)) {
            require $path;
            return;
        }
    }
});
