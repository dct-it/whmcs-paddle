<?php

/**
 * The client area page of the module: automatic payments and saved cards.
 * It is also Paddle's default payment link (?_ptxn=…).
 */

declare(strict_types=1);

use DCTIT\Paddle\Page\AutoPayPage;

define('CLIENTAREA', true);

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/autoload.php';

AutoPayPage::show();
