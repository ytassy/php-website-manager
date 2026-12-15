<?php

declare(strict_types=1);

$root = dirname(__DIR__);
if (is_file($root . '/var/maintenance')) {
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store, private');
    header('Content-Type: application/json; charset=utf-8');
    echo '{"ok":false,"error":{"code":"MAINTENANCE","message":"Une mise à jour est en cours. Réessayez dans quelques instants."}}';
    exit;
}
require $root . '/vendor/autoload.php';

use WebsiteManager\Controller\ApiController;
use WebsiteManager\Http\Request;
use WebsiteManager\Kernel;
use WebsiteManager\Security\SecurityHeaders;

$request = Request::fromGlobals();
try {
    $context = Kernel::boot($root, $request);
} catch (Throwable $error) {
    Kernel::fail($root, 'api', $error);
}

SecurityHeaders::send($context->config, $context->config->isDev());
(new ApiController($context))->handle();
