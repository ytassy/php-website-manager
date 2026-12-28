<?php

declare(strict_types=1);

/**
 * API de téléchargement des sauvegardes locales.
 *
 * Point d'entrée sans session ni CSRF, protégé par un jeton dédié
 * (security.backup_download_tokens). Lecture seule et exclusivement GET.
 */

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

use WebsiteManager\Audit\AuditLogger;
use WebsiteManager\Backup\BackupDownloadService;
use WebsiteManager\Config\Configuration;
use WebsiteManager\Controller\BackupDownloadController;
use WebsiteManager\Http\Request;
use WebsiteManager\Kernel;
use WebsiteManager\Security\RateLimiter;
use WebsiteManager\Security\SecurityHeaders;
use WebsiteManager\Support\Logger;
use WebsiteManager\Support\Paths;

$request = Request::fromGlobals();
try {
    $config = Configuration::fromFile($root . '/config/Configuration.php');
} catch (Throwable $error) {
    Kernel::fail($root, 'api', $error);
}

date_default_timezone_set($config->timezone());
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

Paths::ensure($config->dataDir(), $config->archiveDir());
$logger = new Logger($config->dataDir() . '/logs', $config->logLevel(), $request->requestId);
$audit = new AuditLogger($config->dataDir() . '/logs', $request->requestId, $request->ip, $request->userAgent);
$limiter = new RateLimiter($config->dataDir() . '/ratelimit');
SecurityHeaders::send($config, $config->isDev());

(new BackupDownloadController(
    $request,
    $logger,
    $audit,
    $limiter,
    new BackupDownloadService($config),
))->handle();
