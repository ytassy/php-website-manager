<?php

declare(strict_types=1);

$root = dirname(__DIR__);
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
