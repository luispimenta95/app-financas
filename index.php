<?php

use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// Na Hostinger o document root é a raiz do projeto, não public/.
if (file_exists($maintenance = __DIR__ . '/storage/framework/maintenance.php')) {
    require $maintenance;
}

require __DIR__ . '/vendor/autoload.php';

(require_once __DIR__ . '/bootstrap/app.php')
    ->handleRequest(Request::capture());
