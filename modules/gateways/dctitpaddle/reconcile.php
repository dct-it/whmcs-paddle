<?php

/**
 * The same check as in the WHMCS cron, by hand:
 * php modules/gateways/dctitpaddle/reconcile.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/autoload.php';

echo json_encode(DCTIT\Paddle\Module::boot()->reconciler->run(100)), "\n";
