<?php

declare(strict_types=1);

$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($vendorAutoload)) {
    require_once $vendorAutoload;
}

$appAutoload = __DIR__ . '/../src/autoload.php';
if (is_file($appAutoload)) {
    require_once $appAutoload;
}
