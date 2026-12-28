<?php

/**
 * PSR-4 loader for DCTIT\Paddle\. No Composer: WHMCS brings its own versions of
 * common packages, and a second copy in a module can clash with them.
 */

declare(strict_types=1);

if (defined('DCTITPADDLE_AUTOLOADER_REGISTERED')) {
    return;
}

define('DCTITPADDLE_AUTOLOADER_REGISTERED', true);

spl_autoload_register(static function (string $class): void {
    $prefix = 'DCTIT\\Paddle\\';

    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';

    if (is_file($file)) {
        require_once $file;
    }
});
