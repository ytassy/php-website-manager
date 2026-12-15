<?php

declare(strict_types=1);

use WebsiteManager\Updater\Updater;
use WebsiteManager\Updater\UpdaterException;

require __DIR__ . '/Updater.php';

$isPost = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST';
$script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
$base = rtrim(dirname(dirname($script)), '/');
$dashboardUrl = $base === '' ? '/' : $base . '/';

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; style-src 'self' 'unsafe-inline'; script-src 'self'; img-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

try {
    $updater = new Updater(__DIR__);
    if ($isPost) {
        $updater->handlePost();
    }
    $data = $updater->viewData();
} catch (UpdaterException $error) {
    if ($isPost) {
        http_response_code($error->status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => ['message' => $error->getMessage(), 'details' => $error->details],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code($error->status);
    header('Content-Type: text/html; charset=utf-8');
    $status = $error->status;
    $message = $error->getMessage();
    define('WM_UPDATER_ERROR', true);
    require __DIR__ . '/error.php';
    exit;
} catch (Throwable $error) {
    if ($isPost) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode([
            'ok' => false,
            'error' => ['message' => 'Une erreur interne est survenue. Consultez les journaux.'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    $status = 500;
    $message = 'Une erreur interne est survenue. Consultez les journaux de l’application.';
    define('WM_UPDATER_ERROR', true);
    require __DIR__ . '/error.php';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
define('WM_UPDATER_VIEW', true);
require __DIR__ . '/view.php';
